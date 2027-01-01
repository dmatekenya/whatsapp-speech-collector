# Installation — Masakhane Overview District v8.3

**Scope:** `masakhane.zazoai.com` only. Do NOT upload this to the parent ZaZoAI
public website. No DigitalOcean commands and no database migrations.

1. Upload `Masakhane_Overview_District_COMPLETE_v8_3.zip` to
   `zazoai.com/public_html/masakhane` in Hostinger File Manager.
2. In Hostinger Terminal run the commands below. They first back up the existing
   demographic module, and then replace all of its files:

```bash
cd "$HOME/domains/zazoai.com/public_html/masakhane" || exit 1
unzip -t Masakhane_Overview_District_COMPLETE_v8_3.zip || exit 1
mkdir -p "$HOME/masakhane-backups" || exit 1
BACKUP="$HOME/masakhane-backups/demographics-pre-district-$(date +%Y%m%d-%H%M%S).tar.gz"
tar -czf "$BACKUP" dashboard-demographics app/pages.php app/view.php || exit 1
printf 'Backup: %s\n' "$BACKUP"
unzip -o Masakhane_Overview_District_COMPLETE_v8_3.zip -d . || exit 1
php refresh-current-overview.php || exit 1
php -l dashboard-demographics/api.php || exit 1
php -l dashboard-demographics/small-groups.php || exit 1
php -l dashboard-demographics/boot-overview-v8.php || exit 1
php -l app/pages.php || exit 1
php -l app/view.php || exit 1
```

3. Verify correct files and no country chart in the currently installed source:

```bash
grep -n "'District','district'" dashboard-demographics/overview-demographics-v8.js
if grep -nE "\['Country','country'\]|Country inferred|district-derived\)" dashboard-demographics/overview-demographics-v8.js; then
    echo 'ERROR: old country chart source still present'
else
    echo 'OK: chart uses District'
fi
```

4. While logged in as dashboard administrator, open:
   https://masakhane.zazoai.com/index.php?page=overview
   Press Ctrl+Shift+R once (desktop), or clear this page's cached JavaScript.
   You should see **Gender | District | Age Group | First Language**.
   Click `Other (small groups)` in District for the admin-only breakdown.
   If that private report is unavailable, the main District chart remains live;
   the publisher's restricted snapshot may not have arrived yet.

5. Open the authenticated API URL in a new signed-in tab:
   https://masakhane.zazoai.com/dashboard-demographics/api.php
   Its JSON should have `dimensions.district` with actual district labels, and
   it should have **no** `dimensions.country`.

Rollback: restore the saved ZIP-era module plus app/pages.php and app/view.php
from the `Backup:` tarball in a maintenance window. Avoid changing QC files.

The included refresh-current-overview.php needs no exec(), shell_exec(), or
system() functions; it only updates demographic copy and cache-busts asset URLs
in existing live PHP source. It saves additional .bak files under your home
backup directory. It does not rewrite the full application or modify data.
