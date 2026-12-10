# Code Rebalance Merge and Hardening Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Bring `main` (PHP 8.5 upgrade) into `chore/code-rebalance`, fix the seven runtime defects the review found, and ship the result alongside a new mobile app release.

**Architecture:** All work happens on `chore/code-rebalance`. `main` is merged in with the branch's code winning every conflict; only `main`'s dependency versions and CI job layout are carried over. The fixes are small, local changes to existing classes plus one new Artisan command that copies `.env` credentials into a tenant's `app_settings`.

**Tech Stack:** Laravel 13, PHP 8.5, Pest 5, stancl/tenancy, Filament 5, maatwebsite/excel 4.

**Spec:** the code review of `chore/code-rebalance` (nine findings) and the owner's three decisions: branch wins the merge, a new app release ships, the fragile code is fixed.

## Global Constraints

- Work on `chore/code-rebalance`. Never commit to `main` directly.
- No commits and no new test files unless the owner asks: the owner commits and writes tests. Each task ends with a check the owner can run.
- Follow `CLAUDE.md` and `.ai/rules/appdatabaseroutes.md` (Eloquent and the query builder, no `DB::` facade unless there is no builder API).
- Acronyms in ALL CAPS in class and method names (`SMSResult`, `ULID`).
- Always use curly braces; explicit parameter and return types; PHPDoc over inline comments.
- No fallback to `.env` at runtime for tenant integrations. That design stays.
- Tests run with `vendor/bin/pest --compact`, not `php artisan test`.

## Decisions already made

| Review finding | Decision |
|---|---|
| 2. Paystack webhook path changed to `v1/paystack/{tenant}/ipn` | Keep. Updating each tenant's Paystack dashboard is a release step (Task 9). |
| 3. `reason` and `phone_number` now required | Keep. The new app release sends them (Task 9). Old installed builds get a 422 until they update; there is no force-update mechanism in the API. |
| 1, 4, 5, 6, 7, 8, 9 | Fixed in Tasks 2 to 8. |

## Review Focus

- A tenant with no integration settings at all: every scheduled command must still finish for the other tenants (Task 3).
- An `enc:` setting that cannot be decrypted: the tenant still boots and only that integration reads as unconfigured (Task 4).
- Running the backfill twice, or on a tenant that already has a value: nothing is overwritten (Task 2).
- A member with no `personal_email`: provisioning does not throw and the admin can see why no password was sent (Task 7).
- A ledger line created by the system (`source_key` set): the API refuses to edit it (Task 8).

---

### Task 1: Merge `main` into the branch

**Files:**
- Modify: `composer.json`, `composer.lock`, `.github/workflows/test-code.yml`, `.gitignore`
- Modify: `app/Exports/**`, `app/Imports/**` (only if maatwebsite/excel 4 requires it)
- Regenerate: `public/js/filament/**`, `public/css/filament/**`, `.claude/skills/**`, `.agents/skills/**`, `.github/skills/**`, `CLAUDE.md`, `AGENTS.md`, `boost.json`

- [ ] **Step 1: Start the merge**

```bash
git checkout chore/code-rebalance
git merge main --no-commit --no-ff
```

Expected: 137 conflicts. "Ours" is the branch, "theirs" is `main`.

- [ ] **Step 2: Take the branch's side for everything generated or branch-owned**

```bash
git checkout --ours -- public .claude .agents .github/skills CLAUDE.md AGENTS.md boost.json .gitignore
git rm app/Exports/Member/GmailExport.php app/Jobs/AccountingEvent/CreateDefaultRequisitionJob.php
```

The two removed files stay deleted: `main` only changed formatting and type hints in them, and nothing on the branch references them. The branch's `.gitignore` already contains `main`'s one added line.

- [ ] **Step 3: Resolve `composer.json` by hand**

Start from the branch's file (`git checkout --ours -- composer.json`), then raise these constraints to `main`'s values:

| Package | Value |
|---|---|
| `php` | `^8.5` |
| `google/apiclient` | `^2.20` |
| `kreait/firebase-php` | `^8.6` |
| `laravel-notification-channels/fcm` | `^6.2` |
| `laravel/framework` | `^13.43` |
| `laravel/pulse` | `^1.11` |
| `laravel/reverb` | `^1.14` |
| `laravel/sanctum` | `^4.5` |
| `laravel/socialite` | `^5.33` |
| `laravel/telescope` | `^5.29` |
| `laravel/tinker` | `^3.2` |
| `livewire/livewire` | `^4.4` |
| `maatwebsite/excel` | `^4.0` |
| `spatie/laravel-activitylog` | `^5.1` |
| `spatie/laravel-backup` | `^10.5` |
| `spatie/laravel-pdf` | `^2.14` |
| `spatie/laravel-permission` | `^8.4` |
| `barryvdh/laravel-ide-helper` | `^3.8` |
| `carthage-software/mago` | `^1.60` |
| `larastan/larastan` | `^3.15` |
| `pestphp/pest` | `^5.3` |

Keep the branch's additions untouched: `filament/filament ^5.8`, `laravel/ai ^0.11.2`, `spatie/laravel-model-states ^2.14`, and the `PRF\\PHPStan\\` dev autoload entry.

- [ ] **Step 4: Rebuild the lock file from `main`'s lock**

```bash
git checkout --theirs -- composer.lock
composer update filament/filament laravel/ai spatie/laravel-model-states --with-all-dependencies
```

This keeps every version `main` already runs in production and only adds what the branch needs. The post-autoload hook runs `filament:upgrade`, which republishes `public/js/filament` and `public/css/filament`.

- [ ] **Step 5: Resolve `.github/workflows/test-code.yml`**

Take the branch's file (`git checkout --ours`), then apply three things from `main`:
- `php-version: "8.5"`
- `actions/cache@v6`
- the whole `result` job named `Test code` (it is the stable check name branch protection requires; the branch renamed the shard job, so without it the required check never reports)

Keep the branch's `Check class file names` step and its `vendor/bin/pest --compact --shard=…` test command.

- [ ] **Step 6: Regenerate the Boost files**

```bash
php artisan boost:update --no-interaction
```

Expected: `.claude/skills`, `.agents/skills`, `.github/skills`, `CLAUDE.md`, `AGENTS.md` rewritten for Boost `^2.10`. Check that the "PRF SuperApp API - Architecture Guide" section is still at the bottom of `CLAUDE.md`.

- [ ] **Step 7: Confirm `main`'s three behaviour changes survived**

```bash
git diff main -- app/Http/Controllers/API/PaymentTypeController.php | grep -n limit
git grep -n "function " -- app/Helpers/Utils.php | grep -i -n "format"
git diff main --stat -- app/Exports/AccountingEvent/Export.php app/Exports/Requisition/Export.php
```

`main` commits `4d73b684` (payment types limit) and `efb1b601` (number formatting in the two exports and `Utils`) must be present in the merged files. If the branch rewrote one of those files and the change is gone, port it by hand.

- [ ] **Step 8: Make the exports and imports work on maatwebsite/excel 4**

The branch was written against excel `^3.1`. `main` commit `43ba7c91` shows the pattern excel 4 needs: `query(): Builder`, `map(mixed $row): array`, and updated import concerns. Apply the same to every class under `app/Exports` and `app/Imports` that the branch added or rewrote.

```bash
composer dump-autoload --optimize --strict-psr --no-interaction
vendor/bin/phpstan analyse app/Exports app/Imports --memory-limit=4G --no-progress
```

Expected: no PSR-4 mismatches, no signature-compatibility errors.

- [ ] **Step 9: Verify the merge**

```bash
git diff --name-only --diff-filter=U
php artisan migrate:fresh --seed --env=testing
vendor/bin/pest --compact
```

Expected: no unmerged paths, migrations run on a clean database, suite green on PHP 8.5.

---

### Task 2: Backfill `.env` credentials into a tenant's settings (finding 1)

**Files:**
- Create: `app/Console/Commands/Tenant/BackfillIntegrationSettingsCommand.php`

**Interfaces:**
- Consumes: `AppSetting::get()`, `AppSetting::set(string $key, mixed $value, ?string $group, string $type)`, `PRFIntegration::isSecretSetting()`, `TenantIntegrations::isConfigured()`
- Produces: `php artisan tenants:backfill-integrations {tenant : Tenant slug} {--dry-run}`

- [ ] **Step 1: Create the command**

```bash
php artisan make:command Tenant/BackfillIntegrationSettingsCommand --no-interaction
```

Behaviour:
- Takes exactly one tenant slug. It never loops over all tenants: the `.env` credentials belong to one organisation and must not be copied into another.
- Initialises tenancy for that tenant, and ends it in a `finally`.
- For each row below, reads the variable with `Illuminate\Support\Env::get()`. If the variable is filled and `AppSetting::get($key)` is blank, writes it with `AppSetting::set()`. A setting that already has a value is never overwritten.
- `--dry-run` writes nothing.
- Prints a table: setting key, action (`written`, `kept existing`, `no env value`). Secret values are never printed.
- Ends by printing, per `PRFIntegration` case, whether `isConfigured()` is now true.
- Returns `self::FAILURE` when the slug matches no tenant.

| Env variable | Setting key | Type |
|---|---|---|
| `PAYSTACK_SECRET_KEY` | `payments.paystack_secret_key` | string |
| `PAYSTACK_PUBLIC_KEY` | `payments.paystack_public_key` | string |
| `PAYSTACK_CALLBACK_URL` | `payments.paystack_callback_url` | string |
| `SMS_PROVIDER` | `sms.driver` | string |
| `ADVANTA_BASE_URL` | `sms.advanta_base_url` | string |
| `ADVANTA_API_KEY` | `sms.advanta_api_key` | string |
| `ADVANTA_PARTNER_ID` | `sms.advanta_partner_id` | string |
| `ADVANTA_SHORT_CODE` | `sms.advanta_short_code` | string |
| `AFRICAS_TALKING_USERNAME` | `sms.africas_talking_username` | string |
| `AFRICAS_TALKING_API_KEY` | `sms.africas_talking_api_key` | string |
| `GEMINI_API_KEY` | `ai.api_key` | string |
| `GEMINI_MODEL` | `ai.model` (strip a leading `models/`) | string |
| `GEMINI_MAX_OUTPUT_TOKENS` | `ai.max_output_tokens` | integer |

Two special cases:
- When `ai.api_key` is written, also write `ai.provider` = `gemini`.
- Firebase: read the file at the path in `FIREBASE_CREDENTIALS` (falling back to `GOOGLE_APPLICATION_CREDENTIALS`) and write its contents to `firebase.service_account_json`. Skip with `no env value` when the path is unset or the file is unreadable.

Encryption needs no code here: confirm `AppSettingObserver` calls `encryptSecretValue()` on save, so secrets written through `AppSetting::set()` are stored with the `enc:` prefix.

- [ ] **Step 2: Verify locally**

```bash
php artisan tenants:backfill-integrations <slug> --dry-run
php artisan tenants:backfill-integrations <slug>
php artisan tenants:backfill-integrations <slug>
```

Expected: the dry run lists `written` rows and changes nothing; the first real run writes them; the second run shows `kept existing` for every row.

---

### Task 3: One tenant's failure must not stop the others (finding 5)

**Files:**
- Modify: `app/Console/Concerns/RunsForEachTenant.php`
- Modify: the eleven callers found by `git grep -n "forEachTenant(" -- app/Console/Commands`

**Interfaces:**
- Produces: `forEachTenant(callable $callback, bool $activeOnly = true): void` (unchanged signature) and `protected function tenantExitCode(): int`

- [ ] **Step 1: Catch per tenant in the trait**

- Move `tenancy()->initialize($tenant)` inside the `try`, so a tenant that fails to boot is handled the same way.
- Catch `Throwable`: call `report($exception)`, print `$this->error("Tenant {$tenant->id}: {$exception->getMessage()}")`, and append the tenant id to a `list<string>` property `$failedTenants`.
- Keep `tenancy()->end()` in the `finally`.
- Add `tenantExitCode(): int`, returning `self::FAILURE` when `$failedTenants` is not empty and `self::SUCCESS` otherwise.

- [ ] **Step 2: Use the exit code in every caller**

In each of the eleven commands, replace the final `return self::SUCCESS;` that follows the `forEachTenant()` call with `return $this->tenantExitCode();`. Early returns for invalid input stay as they are.

- [ ] **Step 3: Verify**

With two local tenants, one with no Paystack settings:

```bash
php artisan schedule:test --name="PollPaymentStatusCommand"
```

Expected: an error line for the unconfigured tenant, the other tenant processed, non-zero exit code.

---

### Task 4: An unreadable secret must not take the tenant down (finding 6)

**Files:**
- Modify: `app/Models/AppSetting.php` (`get()`, `castValue()`)

- [ ] **Step 1: Treat an undecryptable value as unset**

- In `AppSetting::get()`, catch `Illuminate\Contracts\Encryption\DecryptException` around the `castStoredValue()` call and return `$default`.
- In `castValue()`, catch the same exception and return `null`, so the Filament settings page still renders.
- Log once per tenant and key per hour: guard the `report()` call with `Cache::add("app_setting_undecryptable_{$tenantId}_{$key}", true, 3600)`. Without the guard this would log on every request.
- `castStoredValue()` itself keeps throwing; the migration's `down()` depends on that.

Result: `LoadTenantSettings` needs no change. The affected integration reads as blank, `TenantIntegrations::isConfigured()` returns false for it, and it fails closed while everything else works.

- [ ] **Step 2: Verify**

In a local tenant, set `payments.paystack_secret_key`'s stored value to `enc:garbage`, clear the cache, and load any API route for that tenant.

Expected: the request succeeds, one log entry, and Paystack reports as not configured.

---

### Task 5: Registering with a deleted account's email returns 422 (finding 4)

**Files:**
- Modify: `app/Jobs/Auth/RegisterJob.php`

- [ ] **Step 1: Look up trashed users too**

- Change the lookup to `User::withTrashed()->where('email', $email)->first()`.
- When the found user is trashed, throw `ValidationException::withMessages(['email' => 'The email has already been taken.'])`. This is the response `main` gives today.
- The existing password-check path for live users is unchanged.

- [ ] **Step 2: Verify**

Soft-delete a local user, then `POST` the register route with that email.

Expected: 422 with an `email` error, not a 500.

---

### Task 6: A rejected SMS receipt is recorded as failed (finding 7)

**Files:**
- Modify: `app/Jobs/ReceiptDelivery/DeliverJob.php`

- [ ] **Step 1: Inspect the `SMSResult`**

- Capture the value of the `match` for the SMS arm.
- When it is an `SMSResult` whose `status` is `PRFSMSStatus::FAILED`, update the delivery to `PRFDeliveryStatus::FAILED` with `error` = `'The SMS provider rejected the message.'` and return without retrying. Provider rejections (bad sender ID, no credit) do not succeed on retry.
- First confirm in `app/Services/SMS/SMSGateway.php` that a provider rejection is returned as `FAILED` and not thrown; if a gateway throws instead, the existing `failed()` handler already covers it.

- [ ] **Step 2: Verify**

Bind a fake `SMSGatewayInterface` returning `new SMSResult(null, PRFSMSStatus::FAILED)` in Tinker or a scratch test, and dispatch the job.

Expected: the `receipt_deliveries` row is `FAILED` with the error text and `sent_at` is null.

---

### Task 7: A failed credentials email is visible to the admin (finding 8)

**Files:**
- Modify: `app/Jobs/Member/ProvisionWorkspaceAccountJob.php`

`WorkspaceDirectoryInterface` has no password-reset method, so the job cannot recover the password itself. The fix makes the failure visible instead of silent.

- [ ] **Step 1: Guard the notification**

- When `personal_email` is blank, skip the send.
- Wrap `notifyNow()` in a `try`/`catch (Throwable)` and `report()` the exception.
- In both cases keep `workspace_status` as `PROVISIONED` (the mailbox does exist) and set `workspace_error` to `'Mailbox created, but the temporary password could not be emailed. Reset the password in Google Admin.'`
- Do not rethrow: a retry cannot help, because the password is gone.

- [ ] **Step 2: Verify**

Provision a local member whose `personal_email` is null, using `FakeWorkspaceDirectory`.

Expected: the job completes, status is `PROVISIONED`, `workspace_error` holds the message, and the member page in Filament shows it.

---

### Task 8: Ledger edits cannot flip a line's direction (finding 9)

**Files:**
- Modify: `app/Http/Requests/LedgerEntry/UpdateRequest.php`

- [ ] **Step 1: Add an `after()` hook, in the style of `Mission/CancelRequest`**

Load the entry by `$this->route('ulid')` with its `ledgerCategory`, then add errors for two cases:
- `source_key` is filled: error on `ulid`, `'This line was posted automatically and cannot be edited.'`
- `ledger_category_ulid` is present and the new category's `kind` differs from the current one: error on `ledger_category_ulid`, `'A line can only move to a category of the same kind. Delete it and record a new one.'`

With the kind fixed, `flow` and `receipt_number` stay valid, so `UpdateJob` needs no change.

- [ ] **Step 2: Verify**

`PATCH` an income line to an expense category, and `PATCH` one leg of a transfer.

Expected: 422 for both; a change between two income categories still returns 200.

---

### Task 9: Release

- [ ] **Step 1: Before deploy**
  - Back up the production database.
  - List production tenants and note which hold credentials in `.env` only.
  - Confirm the mobile release sends `reason` on mission cancel and reject, and `phone_number` on member create.

- [ ] **Step 2: Deploy and migrate**
  - Merge `chore/code-rebalance` into `main` (a clean merge after Task 1) and deploy on PHP 8.5.
  - Run `php artisan migrate --force` (20 new migrations).
  - Run `php artisan tenants:backfill-integrations <slug> --dry-run`, review, then run it for real for the tenant that owns the `.env` credentials. If the values live in a `.env` file and config is cached, run `php artisan config:clear` first.

- [ ] **Step 3: Paystack**
  - In each tenant's Paystack dashboard, change the webhook URL to `https://<api-host>/api/v1/paystack/<tenant>/ipn`.
  - Do this straight after deploy. Until then Paystack retries failed webhooks and the five-minute poller confirms payments, so nothing is lost, only delayed.

- [ ] **Step 4: Smoke test in production**
  - One real Paystack payment end to end, with the webhook received.
  - One SMS sent.
  - `php artisan schedule:run` exits 0.
  - Admin panel loads for each tenant.

- [ ] **Step 5: Publish the new app build.**
