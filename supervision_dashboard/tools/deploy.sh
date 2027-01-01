#!/usr/bin/env bash
# Put the dashboard code of this git clone on the live site. Run on Hostinger, in the clone.
#
#   bash supervision_dashboard/tools/deploy.sh              dry run: lists the files that would change
#   bash supervision_dashboard/tools/deploy.sh --apply      back up those files, then copy them
#   bash supervision_dashboard/tools/deploy.sh --rollback   undo the last deploy
#
# Never touches private/ and never deletes live files it didn't add. Stops if a live file was
# edited by hand since the last deploy, so nobody's work is lost: bring that edit into git first.
set -euo pipefail

MODE="${1:---dry-run}"
case "$MODE" in --dry-run|--apply|--rollback) ;; *) echo "Unknown option: $MODE" >&2; exit 2 ;; esac

LIVE="${LIVE:-$HOME/domains/zazoai.com/public_html/masakhane}"
STATE="$HOME/dashboard-deploys"
# The commit holding SC's live code as downloaded on 2027-01-01: what "unedited" means at first.
FIRST_BASE="6f03ca77493bdd7ac3d486d98aad34d395d6a9ce"

cd "$(git rev-parse --show-toplevel)"
[[ -f "$LIVE/index.php" && -d "$LIVE/private" ]] || { echo "STOP: no dashboard at $LIVE" >&2; exit 1; }
umask 077; mkdir -p "$STATE"

# ========
# ROLLBACK
# ========
if [[ "$MODE" == "--rollback" ]]; then
  [[ -f "$STATE/last" ]] || { echo "Nothing to roll back."; exit 0; }
  B="$STATE/$(cat "$STATE/last")"
  (cd "$B/files" && find . -type f) | while IFS= read -r f; do cp -p "$B/files/$f" "$LIVE/$f.new"; mv "$LIVE/$f.new" "$LIVE/$f"; done
  while IFS= read -r f; do rm -f "$LIVE/$f"; done <"$B/added"
  if [[ -s "$B/base" ]]; then cp "$B/base" "$STATE/commit"; else rm -f "$STATE/commit"; fi
  rm "$STATE/last"
  echo "Rolled back to the code from before $(basename "$B")."
  exit 0
fi

# =======
# COMPARE
# =======
[[ -z "$(git status --porcelain)" ]] || { echo "STOP: this clone has local edits." >&2; exit 1; }
BASE=$(cat "$STATE/commit" 2>/dev/null || echo "$FIRST_BASE")
git cat-file -e "$BASE^{commit}" || { echo "STOP: commit $BASE is missing; clone without --depth." >&2; exit 1; }

CHANGED=(); ADDED=(); EDITED=()
while IFS= read -r path; do
  f="${path#supervision_dashboard/}"
  case "$f" in
    private/*|tools/*|docs/*|*.md|README.html|.gitignore) continue ;;
  esac
  if [[ ! -e "$LIVE/$f" ]]; then ADDED+=("$f")
  elif ! cmp -s "$path" "$LIVE/$f"; then
    CHANGED+=("$f")
    git show "$BASE:$path" 2>/dev/null | cmp -s - "$LIVE/$f" || EDITED+=("$f")
  fi
done <<<"$(git ls-files supervision_dashboard)"

echo "Deploying $(git log -1 --format='%h %s')"
for f in ${CHANGED[@]+"${CHANGED[@]}"}; do echo "  change  $f"; done
for f in ${ADDED[@]+"${ADDED[@]}"}; do echo "  add     $f"; done
if (( ${#CHANGED[@]} + ${#ADDED[@]} == 0 )); then echo "The live site already matches."; fi
if (( ${#EDITED[@]} )); then
  echo "STOP: edited on the live site since the last deploy:" >&2
  printf '  %s\n' "${EDITED[@]}" >&2
  exit 1
fi
for f in ${CHANGED[@]+"${CHANGED[@]}"} ${ADDED[@]+"${ADDED[@]}"}; do
  if [[ "$f" == *.php ]]; then php -l "supervision_dashboard/$f" >/dev/null || { echo "STOP: PHP error in $f" >&2; exit 1; }; fi
done
if [[ "$MODE" == "--dry-run" ]]; then echo "Dry run. Nothing was changed."; exit 0; fi

# =====
# APPLY
# =====
if (( ${#CHANGED[@]} + ${#ADDED[@]} )); then
  NAME=$(date -u +%Y%m%d-%H%M%S); B="$STATE/$NAME"
  mkdir -p "$B/files"; : >"$B/added"; cat "$STATE/commit" >"$B/base" 2>/dev/null || : >"$B/base"
  for f in ${CHANGED[@]+"${CHANGED[@]}"}; do mkdir -p "$B/files/$(dirname "$f")"; cp -p "$LIVE/$f" "$B/files/$f"; done
  for f in ${ADDED[@]+"${ADDED[@]}"}; do echo "$f" >>"$B/added"; done
  echo "$NAME" >"$STATE/last"
  for f in ${CHANGED[@]+"${CHANGED[@]}"} ${ADDED[@]+"${ADDED[@]}"}; do
    (umask 022; mkdir -p "$LIVE/$(dirname "$f")"; cp "supervision_dashboard/$f" "$LIVE/$f.new"; chmod 644 "$LIVE/$f.new"; mv "$LIVE/$f.new" "$LIVE/$f")
  done
  echo "Deployed. Undo with: bash supervision_dashboard/tools/deploy.sh --rollback"
fi
git rev-parse HEAD >"$STATE/commit"
