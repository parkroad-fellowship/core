# Postgres 16 → 19 upgrade runbook

`manifests/kamal/deploy.yml` already points the `postgres` accessory at `postgres:19.0` with a new
host folder, `pgdata-19`. **Do not run `kamal accessory reboot postgres` outside this runbook**: it
starts an empty 19 cluster, and every app on the server would see empty databases.

## What is on the server

- One Postgres 16.8 container, `prf-core-postgres`, holding 11 databases: `prf`, `prf_stg`,
  `prf_dev`, `pulse`, `hmt`, `analytics`, `kutt`, `postiz`, `prf_import_g9iignf6`,
  `prf_import_unnxytog` and `postgres`. About 5.5 GB on disk.
- 16.x data: `/home/azureuser/prf-core-postgres/data`. It is not touched by this runbook and is the
  rollback.
- 19.x data: `/home/azureuser/prf-core-postgres/pgdata-19`. The 19 image keeps its cluster under
  `/var/lib/postgresql/19/docker`, which is why the mount changed from `/var/lib/postgresql/data` to
  `/var/lib/postgresql`.
- Checked on 2026-12-10:
  - Extensions: `dblink` (prf, prf_stg, prf_dev) and `citext` (analytics), both in the stock image.
  - No MD5 password hashes; `password_encryption` is `scram-sha-256`.
  - Settings are image defaults.

## Downtime

All writes stop from step 2 until step 7, for every app on this Postgres. Plan 30–60 minutes,
mostly the restore.

## Steps

Run on the server (`ssh -i ~/.ssh/id_prfops azureuser@<server>`) unless marked **local**.

1. **See who is connected**, so nothing keeps writing after the dump:

   ```bash
   docker exec prf-core-postgres sh -c 'psql -U $POSTGRES_USER -d postgres -c "select datname, client_addr, application_name, count(*) from pg_stat_activity where datname is not null group by 1,2,3 order by 1"'
   ```

2. **Stop the writers.**
   - **local:**
     ```bash
     kamal app stop -c manifests/kamal/deploy.yml
     kamal app stop -c manifests/kamal/deploy.stg.yml
     kamal app stop -c manifests/kamal/deploy.dev.yml
     ```
   - Then stop the clients of `hmt`, `kutt`, `postiz` and `analytics` that step 1 listed.
   - Re-run step 1: only your own session should remain.

3. **Dump everything** (all databases, roles and grants):

   ```bash
   TS=$(date -u +%Y%m%dT%H%M%SZ); D=/opt/prf/backups/pg16-to-19-$TS
   sudo mkdir -p $D && sudo chown azureuser: $D
   docker exec prf-core-postgres sh -c 'pg_dumpall -U $POSTGRES_USER' | gzip > $D/all.sql.gz
   docker exec prf-core-postgres sh -c 'psql -U $POSTGRES_USER -d prf -At -c "select (select count(*) from tenants), (select count(*) from members), (select count(*) from payments), (select count(*) from app_settings)"' > $D/counts-before.txt
   ls -lh $D; gunzip -t $D/all.sql.gz && echo dump OK
   ```

4. **Start Postgres 19** on the new folder. **local:**

   ```bash
   kamal accessory reboot postgres -c manifests/kamal/deploy.yml
   ```

   The first start runs `init-pgsql.sql`, which creates empty `prf`, `prf_stg` and `prf_dev`
   databases and `tenancy_rls_user`. Drop the empty databases so the restore creates them with
   their original owners and settings:

   ```bash
   docker exec prf-core-postgres sh -c 'psql -U $POSTGRES_USER -d postgres -At -c "select version()"'
   docker exec prf-core-postgres sh -c 'for db in prf prf_stg prf_dev; do dropdb -U $POSTGRES_USER $db; done'
   ```

5. **Restore:**

   ```bash
   gunzip -c $D/all.sql.gz | docker exec -i prf-core-postgres sh -c 'psql -U $POSTGRES_USER -d postgres -q' 2> $D/restore-errors.log
   grep -v -E 'already exists' $D/restore-errors.log | head -40
   ```

   Errors that a role (your `POSTGRES_USER`, `tenancy_rls_user`) "already exists" are expected. Any
   other error needs a look before going on.

6. **Refresh planner statistics and compare row counts:**

   ```bash
   docker exec prf-core-postgres sh -c 'vacuumdb -U $POSTGRES_USER --all --analyze-in-stages'
   docker exec prf-core-postgres sh -c 'psql -U $POSTGRES_USER -d prf -At -c "select (select count(*) from tenants), (select count(*) from members), (select count(*) from payments), (select count(*) from app_settings)"' | diff - $D/counts-before.txt && echo counts match
   docker exec prf-core-postgres sh -c 'psql -U $POSTGRES_USER -d postgres -At -c "select datname from pg_database order by 1"'
   ```

7. **Start the apps.**
   - **local:**
     ```bash
     kamal app boot -c manifests/kamal/deploy.yml
     kamal app boot -c manifests/kamal/deploy.stg.yml
     kamal app boot -c manifests/kamal/deploy.dev.yml
     ```
   - Start the other clients you stopped in step 2.
   - Run `kamal app exec -c manifests/kamal/deploy.yml 'php artisan tenants:rls --force'`, then load
     the admin panel for each tenant.

## Rollback

Until step 7, or if anything looks wrong after it:

1. Revert the `postgres` accessory in `deploy.yml`:
   - `image: postgres:16.8`
   - `directories: data:/var/lib/postgresql/data`
2. **local:** `kamal accessory reboot postgres -c manifests/kamal/deploy.yml`
3. Boot the apps.

The 16.x data in `data/` is exactly as it was at step 2. Anything written to 19 after step 7 is not in
it.

## Afterwards

Keep `/home/azureuser/prf-core-postgres/data` and the `pg16-to-19-*` dump for at least a week, then
delete them to free about 5.5 GB.
