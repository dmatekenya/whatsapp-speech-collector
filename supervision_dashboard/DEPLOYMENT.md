# Masakhane small-group reporting v8.2 — November 2026

## Why the public chart says Other

The DigitalOcean demographic publisher intentionally combines any category with **fewer than three contributors** into `Other (small groups)` before publishing. Consequently, the public JSON does not contain the underlying category labels or hours. A browser change alone cannot retrieve them.

## Architecture

- **Public ZaZoAI:** preserves the combined Other slice, with hover and summary, and adds a link to the authenticated Masakhane Overview.
- **DigitalOcean:** reads PostgreSQL without writes and produces TWO signed representations: suppressed public totals and a restricted set of exact **category-only aggregates**. No participant names, IDs or recordings are sent.
- **Hostinger public receiver:** validates both sets and writes separate, mode-0600 JSON files inside `masakhane/private`: `public_demographics.json` (public-safe) and `admin_demographics.json` (protected).
- **Masakhane admin Overview:** logged-in administrators can click `Other (small groups)` under Gender, Age group or First language, or choose **View small-district breakdown** under Country. A session-protected API returns category names, their proportion of Other, minutes/hours and contributor counts.

No PostgreSQL schema, QC decisions, recordings, or existing main snapshot publisher is modified.

## Installation order

1. **Hostinger ZaZoAI public site:** Back up and upload files from `zazoai_public` to `zazoai.com/public_html/`. Check `php -l api/speech-demographics-ingest.php`. Confirm `public_html/masakhane/private/.htaccess` denies direct web access. Keep all production keys and config files unchanged.
2. **Hostinger Masakhane dashboard:** Back up and upload files from `masakhane_dashboard` to `zazoai.com/public_html/masakhane/`. The existing v8 chart bootstrap needs to be installed and active. Check `php -l dashboard-demographics/small-groups.php`. If your dashboard uses a different JS filename, use the provided unversioned alias and confirm the active script tag.
3. **DigitalOcean (SSH/PowerShell):** Back up `/opt/masakhane-demographics/publish_demographics.py`, then replace it with `digitalocean/publish_demographics.py`. Keep `/opt/masakhane-demographics/publish.key` unchanged. Run a read-only dry run, then run the systemd service once and check its logs.
4. Open ZaZoAI public Projects and Masakhane admin Overview. For the latter, sign in as **admin**, select Other or the small-district action, and confirm category rows render. Supervisor accounts receive 403 for the restricted report.

## Hostinger Terminal example

Run from `~/domains/zazoai.com/public_html` after uploading the **site** ZIP there:

```bash
mkdir -p "$HOME/zazoai-backups"
tar -czf "$HOME/zazoai-backups/public-before-smallgroups-$(date +%Y%m%d%H%M%S).tar.gz" api/speech-demographics-ingest.php assets/speech-progress.js assets/speech-progress.css
unzip -o ZaZoAI_Public_Small_Groups_v8_2.zip
php -l api/speech-demographics-ingest.php
```

Run from `~/domains/zazoai.com/public_html/masakhane` after uploading **admin** ZIP there:

```bash
mkdir -p "$HOME/masakhane-backups"
tar -czf "$HOME/masakhane-backups/admin-before-smallgroups-$(date +%Y%m%d%H%M%S).tar.gz" dashboard-demographics
unzip -o Masakhane_Admin_Small_Group_Details_v8_2.zip
php -l dashboard-demographics/small-groups.php
```

## Windows PowerShell / DigitalOcean

Upload the separate `ZaZoAI_DO_Small_Group_Publisher_v8_2.zip` via Hostinger-independent SCP:

```powershell
scp "$env:USERPROFILE\Downloads\ZaZoAI_DO_Small_Group_Publisher_v8_2.zip" stewart@165.227.73.241:/home/stewart/
ssh stewart@165.227.73.241
```

Then on the droplet:

```bash
cd /home/stewart
unzip -oq ZaZoAI_DO_Small_Group_Publisher_v8_2.zip -d /home/stewart/.zazoai-small-groups-v8
sudo cp -p /opt/masakhane-demographics/publish_demographics.py /opt/masakhane-demographics/publish_demographics.py.before-smallgroups-v8
sudo install -m 700 /home/stewart/.zazoai-small-groups-v8/publish_demographics.py /opt/masakhane-demographics/publish_demographics.py
sudo python3 -m py_compile /opt/masakhane-demographics/publish_demographics.py
sudo python3 /opt/masakhane-demographics/publish_demographics.py --dry-run >/dev/null
sudo systemctl start masakhane-public-demographics.service
sudo journalctl -u masakhane-public-demographics.service -n 20 --no-pager
```

## Validation

- Public `https://zazoai.com/api/speech-progress.php` **must never** contain `private_dimensions` or individual suppressed categories.
- Without an authenticated admin session, `https://masakhane.zazoai.com/dashboard-demographics/small-groups.php?dimension=first_language` returns HTTP 401.
- Signed in as supervisor (non-admin), the same endpoint returns HTTP 403.
- Signed in as admin, returns `status: live`, category-only subgroups, and accurate summary proportions.
- The public main snapshot `public_progress.json` remains unmodified.
- The restricted sidecar contains potentially identifying small-group aggregates. Keep it outside public HTTP access, maintain 0600 permissions, and do not publish it on GitHub.

## Rollback

Restore the backed-up files using Hostinger Terminal and the DigitalOcean publisher backup, then run `sudo systemctl start masakhane-public-demographics.service`. Remove the new restricted endpoint if no longer needed. No database migration or reversal is necessary.
