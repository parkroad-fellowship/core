terraform {
  required_version = ">= 1.9"

  required_providers {
    azurerm = {
      source  = "hashicorp/azurerm"
      version = "~> 4.15"
    }
  }
}

# Configure the Azure Provider. The tenant comes from `az login`.
provider "azurerm" {
  features {}
  subscription_id = "2ecf7a2c-5bd5-4707-993e-e29509bdecb9"
}

variable "ssh_public_key_path" {
  description = "Public half of the prfops key that Kamal and GitHub Actions use"
  type        = string
  default     = "~/.ssh/id_prfops.pub"
}

# Resource Group
resource "azurerm_resource_group" "rg" {
  name     = "prf-core-resource-group"
  location = "South Africa North" # Replace with your preferred Azure region
}

# Virtual Network
resource "azurerm_virtual_network" "vnet" {
  name                = "prf-core-vnet"
  address_space       = ["10.0.0.0/16"]
  location            = azurerm_resource_group.rg.location
  resource_group_name = azurerm_resource_group.rg.name
}

# Subnet
resource "azurerm_subnet" "subnet" {
  name                 = "prf-core-subnet"
  resource_group_name  = azurerm_resource_group.rg.name
  virtual_network_name = azurerm_virtual_network.vnet.name
  address_prefixes     = ["10.0.1.0/24"]

  # Enable Service Endpoint for Microsoft.Storage
  service_endpoints = ["Microsoft.Storage"]
}

# Network Interface
resource "azurerm_network_interface" "nic" {
  name                = "prf-core-server-nic"
  location            = azurerm_resource_group.rg.location
  resource_group_name = azurerm_resource_group.rg.name

  ip_configuration {
    name                          = "ipconfig1"
    subnet_id                     = azurerm_subnet.subnet.id
    private_ip_address_allocation = "Dynamic"
    public_ip_address_id          = azurerm_public_ip.public_ip.id
  }
}

# Public IP. 4.221.155.241: DNS, Kamal (KAMAL_SERVER_IP) and GitHub Actions all point at it,
# so it moves between servers instead of changing.
resource "azurerm_public_ip" "public_ip" {
  name                = "prf-core-public-ip"
  location            = azurerm_resource_group.rg.location
  resource_group_name = azurerm_resource_group.rg.name
  allocation_method   = "Static"
  sku                 = "Standard"

  lifecycle {
    prevent_destroy = true
  }
}

# Virtual Machine. Ubuntu 26.04 LTS; cloud-init installs Docker and unattended security upgrades.
# Everything else (Postgres, Dragonfly, Gotenberg, kamal-proxy, the apps) is booted by Kamal from
# GitHub Actions. To rebuild: apply, then rerun the production and dev deploy workflows.
resource "azurerm_linux_virtual_machine" "vm" {
  name                  = "prf-core-server"
  location              = azurerm_resource_group.rg.location
  resource_group_name   = azurerm_resource_group.rg.name
  network_interface_ids = [azurerm_network_interface.nic.id]
  size                  = "Standard_B2als_v2" # 2 vCPU, 4 GB: the server uses ~2 GB
  custom_data           = base64encode(file("${path.module}/cloud-init.yaml"))

  admin_username = "azureuser"
  admin_ssh_key {
    username   = "azureuser"
    public_key = file(pathexpand(var.ssh_public_key_path))
  }

  os_disk {
    name                 = "prf-core-server-osdisk"
    caching              = "ReadWrite"
    storage_account_type = "StandardSSD_LRS"
    disk_size_gb         = 64
  }

  source_image_reference {
    publisher = "Canonical"
    offer     = "ubuntu-26_04-lts"
    sku       = "server"
    version   = "latest"
  }

  tags = {
    project     = "prf-core"
    environment = "production"
    managed-by  = "terraform"
  }

  lifecycle {
    ignore_changes = [custom_data, source_image_reference[0].version]
  }
}

# Security Group (NSG)
resource "azurerm_network_security_group" "nsg" {
  name                = "prf-core-nsg"
  location            = azurerm_resource_group.rg.location
  resource_group_name = azurerm_resource_group.rg.name

  # Allow SSH (port 22)
  security_rule {
    name                       = "SSH"
    priority                   = 1001
    direction                  = "Inbound"
    access                     = "Allow"
    protocol                   = "Tcp"
    source_port_range          = "*"
    destination_port_range     = "22"
    source_address_prefix      = "*"
    destination_address_prefix = "*"
  }

  # Allow HTTP (port 80)
  security_rule {
    name                       = "HTTP"
    priority                   = 1002
    direction                  = "Inbound"
    access                     = "Allow"
    protocol                   = "Tcp"
    source_port_range          = "*"
    destination_port_range     = "80"
    source_address_prefix      = "*"
    destination_address_prefix = "*"
  }

  # Postgres (5432) and Dragonfly (6379) are not opened: every client runs on the VM's Docker
  # network. Reach them over SSH (ssh -L 5432:localhost:5432 …) when needed.

  # Allow HTTPS (port 443)
  security_rule {
    name                       = "HTTPS"
    priority                   = 1003
    direction                  = "Inbound"
    access                     = "Allow"
    protocol                   = "Tcp"
    source_port_range          = "*"
    destination_port_range     = "443"
    source_address_prefix      = "*"
    destination_address_prefix = "*"
  }


}


# Associate NSG with NIC
resource "azurerm_network_interface_security_group_association" "nsg_association" {
  network_interface_id      = azurerm_network_interface.nic.id
  network_security_group_id = azurerm_network_security_group.nsg.id
}

# Front Door / CDN for the storage account. Off: the app streams media itself, and in Nov-Dec 2026
# the endpoint served 16 successful requests in 30 days for ~$34/month (Front Door Standard base fee).
variable "enable_cdn" {
  description = "Create the Front Door / CDN endpoint in front of blob storage"
  type        = bool
  default     = false
}

# CDN Profile
resource "azurerm_cdn_profile" "cdn_profile" {
  count               = var.enable_cdn ? 1 : 0
  name                = "prf-core-cdn-profile"
  location            = "global"
  resource_group_name = azurerm_resource_group.rg.name
  sku                 = "Standard_Microsoft"
}

# CDN Endpoint
resource "azurerm_cdn_endpoint" "cdn_endpoint" {
  count               = var.enable_cdn ? 1 : 0
  name                = "prf-core-cdn-endpoint"
  profile_name        = azurerm_cdn_profile.cdn_profile[0].name
  location            = "global"
  resource_group_name = azurerm_resource_group.rg.name


  origin {
    name      = "storage-account-origin"
    host_name = azurerm_storage_account.storage_account.primary_blob_host
  }

  origin_host_header = azurerm_storage_account.storage_account.primary_blob_host

  # is_compression_enabled = true

  delivery_rule {
    name  = "EnforceHTTPS"
    order = 1

    request_scheme_condition {
      operator     = "Equal"
      match_values = ["HTTP"]
    }

    url_redirect_action {
      redirect_type = "Found"
      protocol      = "Https"
    }
  }
}

# Storage Account
resource "azurerm_storage_account" "storage_account" {
  name                          = "prfcorestorage" # Must be globally unique
  resource_group_name           = azurerm_resource_group.rg.name
  location                      = azurerm_resource_group.rg.location
  account_tier                  = "Standard"
  account_replication_type      = "LRS"
  public_network_access_enabled = true # Enable public access

  network_rules {

    # default_action = "Deny" # Deny by default for enhanced security
    default_action = "Allow" # Allow by default for public access
    ip_rules = [
      azurerm_public_ip.public_ip.ip_address, # the server's static IP
    ]
    virtual_network_subnet_ids = [
      azurerm_subnet.subnet.id # Allow access from specific subnet
    ]
    bypass = ["AzureServices"] # Allow trusted Azure services
  }

  blob_properties {
    cors_rule {
      allowed_headers = ["*"]
      allowed_methods = ["GET", "POST", "PUT"]
      allowed_origins = [
        "https://prf.test",
        "https://app.parkroadfellowship.org",
        "http://app.parkroadfellowship.org",
        "https://dev.app.parkroadfellowship.org",
        "http://dev.app.parkroadfellowship.org",
      ]
      exposed_headers    = ["*"]
      max_age_in_seconds = 3600
    }

    delete_retention_policy {
      days = 14
    }

    container_delete_retention_policy {
      days = 14
    }
  }

  # Cloudflare proxies media.parkroadfellowship.org straight to blob storage (replaced Front Door).
  # Azure re-verifies this on every update. Cloudflare proxies `media`, so it's verified through the
  # DNS-only asverify.media CNAME -> asverify.prfcorestorage.blob.core.windows.net. Keep that record.
  custom_domain {
    name          = "media.parkroadfellowship.org"
    use_subdomain = true
  }

  depends_on = [azurerm_subnet.subnet] # Ensure subnet is updated first

  lifecycle {
    # Azure applies use_subdomain (the asverify check) but always reports it back as false.
    ignore_changes = [custom_domain[0].use_subdomain]
  }

  tags = {
    environment = "production"
  }
}


# Blob Container
resource "azurerm_storage_container" "blob_container" {
  name                  = "prf-core-container"
  storage_account_id    = azurerm_storage_account.storage_account.id
  container_access_type = "private" # Restrict blob access to authenticated users

}


# Speech to Text Services
resource "azurerm_cognitive_account" "speech_service" {
  name                = "prf-core-speech-service"
  location            = "westeurope" # batch transcription is $0.18/h here; South Africa North bills it at the $1.00 standard rate
  resource_group_name = azurerm_resource_group.rg.name
  kind                = "SpeechServices"
  sku_name            = "S0" # Standard: no fixed fee, billed per audio hour

  tags = {
    environment = "production"
  }
}

# Output the speech service key and endpoint
output "speech_service_key" {
  value     = azurerm_cognitive_account.speech_service.primary_access_key
  sensitive = true
}

output "speech_service_endpoint" {
  value = azurerm_cognitive_account.speech_service.endpoint
}

# Azure AI Foundry: the app's `azure-foundry` AI provider (App Settings → AI) calls
# {ai.endpoint}/openai/v1/chat/completions with the `api-key` header, using the deployment
# name as the model. Enter the three outputs below in the tenant's AI settings.
# Model deployments in prf-core-foundry. Each key is the deployment name the app uses: the tenant
# setting `ai.model` picks the default and `ai.models.{feature}` overrides it per feature
# (for example ai.models.leadership_insights = gpt-5.4). GlobalStandard bills per token;
# capacity is only a rate limit, in thousands of tokens per minute.
variable "foundry_deployments" {
  description = "Deployment name => model, version and capacity (K tokens/minute)"
  type = map(object({
    model    = string
    version  = string
    format   = optional(string, "OpenAI")
    capacity = number
  }))
  default = {
    # Summaries, weather recommendations, social captions: $0.75 in / $4.50 out per 1M tokens.
    "gpt-5.4-mini" = { model = "gpt-5.4-mini", version = "2026-03-17", capacity = 100 }
    # Leadership insights across the system: multi-step reasoning over tool results,
    # $2.50 in / $15 out per 1M tokens. gpt-5.5 is twice that.
    "gpt-5.4" = { model = "gpt-5.4", version = "2026-03-05", capacity = 50 }
  }
}

variable "foundry_default_deployment" {
  description = "Deployment the tenants' ai.model points at"
  type        = string
  default     = "gpt-5.4-mini"
}

variable "enable_ai_foundry" {
  description = "Create prf-core-foundry and its chat deployment (billed per token to this subscription)"
  type        = bool
  default     = true
}

resource "azurerm_ai_services" "ai_foundry" {
  count                 = var.enable_ai_foundry ? 1 : 0
  name                  = "prf-core-foundry"
  location              = azurerm_resource_group.rg.location
  resource_group_name   = azurerm_resource_group.rg.name
  sku_name              = "S0"
  custom_subdomain_name = "prf-core-foundry" # Gives the https://prf-core-foundry.services.ai.azure.com endpoint

  tags = {
    environment = "production"
  }
}

resource "azurerm_cognitive_deployment" "ai_foundry" {
  for_each             = var.enable_ai_foundry ? var.foundry_deployments : {}
  name                 = each.key
  cognitive_account_id = azurerm_ai_services.ai_foundry[0].id

  model {
    format  = each.value.format
    name    = each.value.model
    version = each.value.version
  }

  sku {
    name     = "GlobalStandard"
    capacity = each.value.capacity
  }
}

output "ai_foundry_endpoint" {
  description = "ai.endpoint for the tenant's AI settings"
  value       = var.enable_ai_foundry ? "https://${azurerm_ai_services.ai_foundry[0].custom_subdomain_name}.services.ai.azure.com" : null
}

output "ai_foundry_model" {
  description = "Default deployment for the tenants' ai.model setting"
  value       = var.enable_ai_foundry ? azurerm_cognitive_deployment.ai_foundry[var.foundry_default_deployment].name : null
}

output "ai_foundry_deployments" {
  description = "Every deployment name, for ai.models.{feature} overrides"
  value       = [for name, deployment in azurerm_cognitive_deployment.ai_foundry : name]
}

output "ai_foundry_key" {
  description = "ai.api_key for the tenant's AI settings"
  value       = var.enable_ai_foundry ? azurerm_ai_services.ai_foundry[0].primary_access_key : null
  sensitive   = true
}

# Storage Account Key Output (Optional)
output "storage_account_primary_key" {
  value     = azurerm_storage_account.storage_account.primary_access_key
  sensitive = true
}


# Cost cap. The whole project must stay under $150/month. Azure budgets only alert, so:
#  - the subscription budget emails at 50/80/100% of actual spend and when the month is
#    forecast to pass the cap;
#  - fixed costs (VM, disk, IP, registry, storage) are known, so the only open-ended costs are
#    usage-billed AI: Foundry tokens and Speech transcription. When the AI budget or the whole
#    subscription reaches 100%, the ai-cost-guard runbook turns off public network access to
#    both (AI and transcription jobs then log and skip), and a schedule turns it back on at
#    00:10 UTC on the 1st of each month.
#  Cost data reaches budgets with a delay of up to a day, so the cap can be passed by a little.
variable "monthly_budget_usd" {
  description = "Hard monthly cap for the whole subscription"
  type        = number
  default     = 150
}

variable "foundry_monthly_budget_usd" {
  description = "Monthly cap for AI (Foundry tokens + Speech); both are switched off when it is reached"
  type        = number
  default     = 50
}

variable "budget_alert_emails" {
  description = "Who gets budget alerts"
  type        = list(string)
  default     = ["engineering@parkroadfellowship.org", "adulu@parkroadfellowship.org"]
}

locals {
  budget_thresholds = { "50pct" = 50, "80pct" = 80, "100pct" = 100 }
  budget_start      = formatdate("YYYY-MM-01'T'00:00:00Z", timestamp())
  # Usage-billed AI resources the cost guard switches off and on.
  ai_guarded_resource_ids = var.enable_ai_foundry ? {
    foundry = azurerm_ai_services.ai_foundry[0].id
    speech  = azurerm_cognitive_account.speech_service.id
  } : {}
}

data "azurerm_subscription" "current" {}

resource "azurerm_consumption_budget_subscription" "monthly" {
  name            = "prf-monthly-cap"
  subscription_id = data.azurerm_subscription.current.id
  amount          = var.monthly_budget_usd
  time_grain      = "Monthly"

  time_period {
    start_date = local.budget_start
  }

  dynamic "notification" {
    for_each = local.budget_thresholds
    content {
      enabled        = true
      threshold      = notification.value
      operator       = "GreaterThanOrEqualTo"
      threshold_type = "Actual"
      contact_emails = var.budget_alert_emails
      contact_groups = notification.value == 100 && var.enable_ai_foundry ? [azurerm_monitor_action_group.foundry_cost_guard[0].id] : []
    }
  }

  notification {
    enabled        = true
    threshold      = 100
    operator       = "GreaterThanOrEqualTo"
    threshold_type = "Forecasted"
    contact_emails = var.budget_alert_emails
  }

  lifecycle {
    ignore_changes = [time_period]
  }
}

resource "azurerm_consumption_budget_resource_group" "foundry_monthly" {
  count             = var.enable_ai_foundry ? 1 : 0
  name              = "prf-core-ai-monthly"
  resource_group_id = azurerm_resource_group.rg.id
  amount            = var.foundry_monthly_budget_usd
  time_grain        = "Monthly"

  time_period {
    start_date = local.budget_start
  }

  filter {
    dimension {
      name     = "ResourceId"
      operator = "In"
      values   = [for id in values(local.ai_guarded_resource_ids) : lower(id)]
    }
  }

  dynamic "notification" {
    for_each = local.budget_thresholds
    content {
      enabled        = true
      threshold      = notification.value
      operator       = "GreaterThanOrEqualTo"
      threshold_type = "Actual"
      contact_emails = var.budget_alert_emails
      contact_groups = notification.value == 100 ? [azurerm_monitor_action_group.foundry_cost_guard[0].id] : []
    }
  }

  lifecycle {
    ignore_changes = [time_period]
  }
}

# The runbook that switches Foundry off (budget reached) and on (new month).
resource "azurerm_automation_account" "cost_guard" {
  count               = var.enable_ai_foundry ? 1 : 0
  name                = "prf-core-cost-guard"
  location            = azurerm_resource_group.rg.location
  resource_group_name = azurerm_resource_group.rg.name
  sku_name            = "Basic" # first 500 job minutes a month are free

  identity {
    type = "SystemAssigned"
  }
}

resource "azurerm_role_assignment" "cost_guard" {
  for_each             = local.ai_guarded_resource_ids
  scope                = each.value
  role_definition_name = "Cognitive Services Contributor"
  principal_id         = azurerm_automation_account.cost_guard[0].identity[0].principal_id

  # A replaced account keeps its resource ID, so the assignment would otherwise not be re-created.
  lifecycle {
    replace_triggered_by = [azurerm_cognitive_account.speech_service]
  }
}

resource "azurerm_automation_runbook" "foundry_cost_guard" {
  count                   = var.enable_ai_foundry ? 1 : 0
  name                    = "ai-cost-guard"
  location                = azurerm_resource_group.rg.location
  resource_group_name     = azurerm_resource_group.rg.name
  automation_account_name = azurerm_automation_account.cost_guard[0].name
  runbook_type            = "PowerShell72"
  log_progress            = false
  log_verbose             = false
  description             = "Disables (budget reached) or enables (new month) public access to Foundry and Speech"

  lifecycle {
    # Azure reads PowerShell72 back as "PowerShell" (runtime 7.2), which would force a replacement.
    ignore_changes = [runbook_type]
  }

  content = <<-POWERSHELL
    param(
      [object] $WebhookData,
      [string] $Action = "disable"
    )
    $ErrorActionPreference = "Stop"
    Connect-AzAccount -Identity | Out-Null
    $access = if ($Action -eq "enable") { "Enabled" } else { "Disabled" }
    $body = @{ properties = @{ publicNetworkAccess = $access } } | ConvertTo-Json -Depth 5
    foreach ($id in @(${join(", ", [for id in values(local.ai_guarded_resource_ids) : "\"${id}\""])})) {
      $response = Invoke-AzRestMethod -Method PATCH -Payload $body -Path "$id`?api-version=2024-10-01"
      if ($response.StatusCode -ge 300) { throw "Update of $id failed: $($response.StatusCode) $($response.Content)" }
      Write-Output "$(Split-Path $id -Leaf) public network access: $access"
    }
  POWERSHELL
}

resource "azurerm_automation_webhook" "foundry_disable" {
  count                   = var.enable_ai_foundry ? 1 : 0
  name                    = "ai-disable"
  resource_group_name     = azurerm_resource_group.rg.name
  automation_account_name = azurerm_automation_account.cost_guard[0].name
  runbook_name            = azurerm_automation_runbook.foundry_cost_guard[0].name
  expiry_time             = timeadd(local.budget_start, "87600h") # 10 years
  parameters = {
    action = "disable"
  }

  lifecycle {
    ignore_changes = [expiry_time]
  }
}

resource "azurerm_monitor_action_group" "foundry_cost_guard" {
  count               = var.enable_ai_foundry ? 1 : 0
  name                = "prf-ai-cost-guard"
  resource_group_name = azurerm_resource_group.rg.name
  short_name          = "aicostcap"

  automation_runbook_receiver {
    name                    = "disable-ai"
    automation_account_id   = azurerm_automation_account.cost_guard[0].id
    runbook_name            = azurerm_automation_runbook.foundry_cost_guard[0].name
    webhook_resource_id     = azurerm_automation_webhook.foundry_disable[0].id
    is_global_runbook       = false
    service_uri             = azurerm_automation_webhook.foundry_disable[0].uri
    use_common_alert_schema = true
  }
}

resource "azurerm_automation_schedule" "monthly_reenable" {
  count                   = var.enable_ai_foundry ? 1 : 0
  name                    = "first-of-month"
  resource_group_name     = azurerm_resource_group.rg.name
  automation_account_name = azurerm_automation_account.cost_guard[0].name
  frequency               = "Month"
  interval                = 1
  month_days              = [1]
  timezone                = "Etc/UTC"
  start_time              = timeadd(formatdate("YYYY-MM-01'T'00:10:00Z", timeadd(timestamp(), "744h")), "0h")

  lifecycle {
    ignore_changes = [start_time]
  }
}

resource "azurerm_automation_job_schedule" "monthly_reenable" {
  count                   = var.enable_ai_foundry ? 1 : 0
  resource_group_name     = azurerm_resource_group.rg.name
  automation_account_name = azurerm_automation_account.cost_guard[0].name
  schedule_name           = azurerm_automation_schedule.monthly_reenable[0].name
  runbook_name            = azurerm_automation_runbook.foundry_cost_guard[0].name
  parameters = {
    action = "enable"
  }
}

# Container registry for the Kamal images (prfcore.azurecr.io). Basic includes 10 GB; the purge
# task below keeps it near that by deleting all but the newest 5 tags per repository and any
# untagged manifest (old builds and build-cache layers) older than 7 days. The newest 5 tags always
# include the running and rollback images, so don't lock images: acr purge skips locked images
# forever. To find and unlock any that were locked:
#   for r in $(az acr repository list -n prfcore -o tsv); do
#     az acr manifest list-metadata -r prfcore -n "$r" \
#       --query "[?changeableAttributes.deleteEnabled==`false`].digest" -o tsv |
#     while read d; do az acr repository update -n prfcore --image "$r@$d" --delete-enabled true; done
#   done
# Run the purge now instead of waiting for 03:00 UTC: az acr task run -r prfcore -n purge-old-images
resource "azurerm_resource_group" "registry" {
  name     = "prf-core-remote-resource-group"
  location = "South Africa North"
  tags = {
    "prf-core-remote" = "registry"
  }
}

resource "azurerm_container_registry" "acr" {
  name                = "prfcore"
  resource_group_name = azurerm_resource_group.registry.name
  location            = azurerm_resource_group.registry.location
  sku                 = "Basic"
  admin_enabled       = true # Kamal and GitHub Actions log in with the admin password

  tags = {
    "prf-core-remote" = "registry"
  }
}

resource "azurerm_container_registry_task" "purge_old_images" {
  name                  = "purge-old-images"
  container_registry_id = azurerm_container_registry.acr.id
  timeout_in_seconds    = 3600

  platform {
    os = "Linux"
  }

  encoded_step {
    task_content = base64encode(<<-YAML
      version: v1.1.0
      steps:
        - cmd: acr purge --filter 'prf/.*:.*' --filter 'hmt/.*:.*' --ago 7d --keep 5 --untagged
          disableWorkingDirectoryOverride: true
          timeout: 3600
    YAML
    )
  }

  timer_trigger {
    name     = "daily"
    schedule = "0 3 * * *"
    enabled  = true
  }
}
