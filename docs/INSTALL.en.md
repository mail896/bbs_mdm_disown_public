# Installation and Operation

This guide describes the runtime requirements for DISOWN version 2.6.

## 1. Requirements

- Debian/Apache with PHP 8.x.
- MariaDB or MySQL.
- PHP extensions: `mysqli`, `curl`, `json`, `openssl`.
- Web-server write access to required runtime/log paths.
- Jamf School API access for device lookup and Jamf unenroll.
- Apple School Manager API account for device lookup and MDM service assignment.
- Apple School Manager Device Management Service for the release broker with device release permission enabled.
- NanoDEP `v0.7.0` or compatible for ADE/DEP API access.
- `systemd`, `curl`, `openssl`, `jq` for setup and diagnostics.

## 2. Directories

Recommended layout:

```text
/var/www/sicher.bbs-einbeck.de/disown          # production
/var/www/sicher.bbs-einbeck.de/disown-dev      # development
/srv/protected/disown                          # protected app data, if needed
/srv/disown-protected/asm-release-broker              # NanoDEP token, key, DB
/etc/disown                                    # runtime configuration
```

`/srv/protected` and `/etc/disown` must not be reachable through the web server.

## 3. Application Configuration

Runtime configuration lives outside the repository. Typical files:

```text
/etc/disown/db.conf
/etc/disown/jamf.conf
/etc/disown/asm-api.conf
/etc/disown/asm-release-broker.conf
```

Public and example configurations only contain placeholders. Never commit secrets.

## 4. ASM/ADE Release Broker

Since version 2.0 DISOWN automates the Apple release in two steps:

1. The Apple School Manager Public API assigns exactly one device to the release-broker MDM service.
2. NanoDEP performs the ADE/DEP disown call for this broker.

### 4.1 Create the Release Broker in ASM

1. Create a new Device Management Service in Apple School Manager, e.g. `asm-release-broker`.
2. Upload a dedicated certificate/public key.
3. Enable `Allow this device management service to release devices`.
4. Download the service token.
5. Store the token and private key below `/srv/disown-protected/asm-release-broker`.

Example files:

```text
/srv/disown-protected/asm-release-broker/asm-release-broker.key
/srv/disown-protected/asm-release-broker/asm-release-broker-public.pem
/srv/disown-protected/asm-release-broker/asm-release-broker-token.p7m
/srv/disown-protected/asm-release-broker/nanodep-api.key
/srv/disown-protected/asm-release-broker/nanodep-db/
```

Permissions should be restrictive:

```bash
chown -R root:root /srv/disown-protected/asm-release-broker
chmod 711 /srv/disown-protected
chmod 700 /srv/disown-protected/asm-release-broker
chmod 600 /srv/disown-protected/asm-release-broker/*.key
chmod 600 /srv/disown-protected/asm-release-broker/nanodep-api.key
setfacl -m u:www-data:--x /srv/disown-protected
setfacl -m u:www-data:r-x /srv/disown-protected/asm-release-broker
setfacl -m u:www-data:r /srv/disown-protected/asm-release-broker/nanodep-api.key
setfacl -R -m u:www-data:rwX /srv/disown-protected/asm-release-broker/nanodep-db
```

Grant `www-data` user ACLs, not group ownership. This keeps other local users
who are members of the `www-data` group out of the broker secret directory.

### 4.2 Prepare NanoDEP

NanoDEP may be staged locally, for example:

```text
/tmp/nanodep-test/nanodep-linux-amd64-v0.7.0
```

Import the ASM token once into the NanoDEP storage. Depending on the token format, the `.p7m` file downloaded from ASM can be processed directly. If ASM provides an S/MIME file with headers, use `openssl smime -decrypt` without `-inform DER`.

After import, this check must work:

```bash
curl -sS http://127.0.0.1:9001/version
```

### 4.3 Install the systemd Service

The repository contains the installer:

```bash
sudo /var/www/sicher.bbs-einbeck.de/disown/tools/install-nanodep-service.sh
```

The service:

- is named `disown-nanodep.service`
- runs as `www-data`
- listens only on `127.0.0.1:9001`
- uses `/srv/disown-protected/asm-release-broker/nanodep-db`
- reads the API key from `/srv/disown-protected/asm-release-broker/nanodep-api.key`

Check:

```bash
systemctl status disown-nanodep.service --no-pager
curl -sS http://127.0.0.1:9001/version
```

The admin dashboard shows the release broker status and the known ADE token expiration. The expiration value can be read from runtime configuration or a protected token file; secrets and token files remain outside the repository.

### 4.4 Health Check and Log Rotation

Optional, recommended for production:

```bash
sudo /var/www/sicher.bbs-einbeck.de/disown/tools/install-nanodep-monitoring.sh
```

The installer creates:

- `disown-nanodep-health.timer` every 5 minutes.
- `/usr/local/sbin/disown-nanodep-health`.
- `/var/log/disown/nanodep-health.log`.
- `/etc/logrotate.d/disown-nanodep`.

Check:

```bash
systemctl status disown-nanodep-health.timer --no-pager
tail -n 50 /var/log/disown/nanodep-health.log
journalctl -u disown-nanodep.service -n 50 --no-pager
```

### 4.5 App Configuration

Template:

```text
config/asm-release-broker.example.conf
```

Copy it to `/etc/disown/asm-release-broker.conf` and set:

```bash
ASM_JAMF_MDM_SERVER_ID="..."
ASM_BROKER_MDM_SERVER_ID="..."
ASM_BROKER_DEP_BASE_URL="http://127.0.0.1:9001"
ASM_BROKER_DEP_NAME="asm-release-broker"
ASM_BROKER_DEP_API_KEY_FILE="/srv/disown-protected/asm-release-broker/nanodep-api.key"
```

The MDM server IDs come from the Apple School Manager API (`mdmServers`). The tool only assigns the concrete device currently being processed to the broker, never the full fleet.

## 5. Database

The application stores:

- requests
- audit log entries
- KUK devices and local owner history
- clarification cases
- workflow and mail status

Always create a database backup before production changes.

The completion-mail template edited in the admin portal is stored in
`app_settings`, so deployments cannot overwrite it. `templates/mail_release.txt`
is only the versioned default fallback and does not need to be writable by the
web server. DEV and production use separate setting keys.

### 5.1 Upgrade to Version 2.6

Version 2.6 adds persistent Jamf workflow columns and indexes. After a code and database backup, run this from the application directory:

```bash
php migrations/20261017_add_jamf_unenroll_state.php
php migrations/20261020_add_jamf_cleanup.php
php migrations/20261130_add_jamf_manual_override.php
```

The migration is idempotent and classifies existing rows conservatively. A second run should report `Neue Spalten: 0` and `Neue Indizes: 0`.

The reenrollment check is read-only against Jamf and never runs unenroll or ASM/ADE operations. Example user crontab entry:

```cron
17 * * * * /usr/bin/php /var/www/sicher.bbs-einbeck.de/disown/scripts/check_jamf_reenrollments.php --limit=100 >> /path/to/writable/disown-jamf-reenrollment.log 2>&1
```

The cron user must be able to write to the selected log path.

## 6. Testing

Recommended order:

1. Run the automated checks in a configured DEV checkout:

   ```bash
   php tests/test_disown_26_block2.php
   php tests/test_disown_26_block3.php
   php tests/test_disown_26_workflow_store.php
   php scripts/smoke_check.php --url=https://example.org/disown-dev
   ```

   The tests use temporary database tables or injected fixtures and do not perform external Jamf/ASM writes.
2. Open DEV and exercise the supplied demo cases for immediate success, offline/pending, later asynchronous completion, unexpected HTTP `200`, timeout and manual verification.
3. Test bulk processing: only `verified_unmanaged` may continue automatically to ASM/ADE; other devices must remain blocked individually.
4. Confirm that a mail delivery failure does not reopen the completed device workflow.
5. Check the local NanoDEP service.
6. Use exactly one deliberately selected production test device.
7. Verify:
   - Jamf unenroll succeeded.
   - ASM/ADE release succeeded.
   - ASM shows `Date Removed from Organization`.
   - Audit log contains all steps.
   - Mail status is green or red on partial failure.

## 7. Operations

- Create code and DB backups before larger changes.
- Monitor the NanoDEP service.
- Track expiration of broker token and ASM API credentials.
- Only publish sanitized files to the public repository.
- Do not publish `PROJECT_STATE.*`.

### 7.1 Critical Mode and Root Helper

Critical Mode uses a separate password that can only be set from the root CLI. Set or rotate it with:

```bash
sudo php /var/www/sicher.bbs-einbeck.de/disown/scripts/set_critical_password.php
```

The web server receives no general root permission. The installer copies a root-owned helper to `/usr/local/sbin` and grants `www-data` only the explicitly listed log-ACL and backup helper actions through sudoers:

```bash
sudo /var/www/sicher.bbs-einbeck.de/disown/tools/install-settings-root-helper.sh install
sudo /var/www/sicher.bbs-einbeck.de/disown/tools/install-settings-root-helper.sh check
```

The helper deliberately never executes scripts from the writable web root as root. The backup action exclusively starts the root-owned `/usr/local/sbin/backup-disown.sh`. UI write actions require the write role, CSRF protection, active Critical Mode and explicit confirmation; results are audited.

### 7.2 Admin Special Release for Defective Devices

The admin special path is intended for individual defective devices that cannot use the normal WebClip request. Workflow:

1. Check the serial number at the bottom of the admin portal.
2. Review the Jamf data and adjust mail addresses if needed.
3. Create the local request.
4. Process the table row normally through Jamf, ASM/ADE and mail.

Only this single-device admin path intentionally bypasses the school-device blocker. Bulk and WebClip keep the guard against school-owned loaner/cart devices.

## 8. Rollback

If something goes wrong:

1. Restore the web application from backup.
2. Restore the DB backup.
3. Run `systemctl stop disown-nanodep.service` if the broker should be isolated.
4. Review affected requests in the audit log.

Devices already released through ADE/DEP cannot be automatically returned to the organization. They must be re-added through Apple Configurator or the ASM intake process.

### 7.2 Frontend assets since 2.1

Starting with version 2.3, CSS and JavaScript files for the admin, ADE, audit and KUK pages live in `assets/`. The application appends a `filemtime` cache buster automatically, so deployments do not require manual browser-cache clearing.
