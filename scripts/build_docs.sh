#!/usr/bin/env bash
# ===================
# DOCUMENTATION BUILD
# ===================
# Strict build of the documentation site (docs/ -> docs/_site), used by GitHub Actions
# and the pre-commit hook. Needs Quarto and Python 3 (standard library only).
#
#   ./scripts/build_docs.sh
#
# Fails if:
#   - quarto render fails or prints a warning (Quarto has no warnings-as-errors flag);
#   - scripts/check_docs_site.py finds a broken internal link or #anchor, a repeated id,
#     or a page that is not both rendered and in the sidebar.
set -euo pipefail
cd "$(dirname "$0")/.."

# ======
# CHECKS
# ======
for tool in quarto python3; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "$tool not found. See docs/publishing.md for setup." >&2
        exit 1
    fi
done

# ======
# RENDER
# ======
# A fresh output folder, so a page removed from the project can't hide a broken link.
rm -rf docs/_site
log="$(mktemp)"
trap 'rm -f "$log"' EXIT

quarto render docs 2>&1 | tee "$log"

if grep -q 'WARN' "$log"; then
    echo "Documentation build failed: Quarto printed warnings (see above)." >&2
    exit 1
fi

# =====
# LINKS
# =====
quarto inspect docs | python3 scripts/check_docs_site.py docs
