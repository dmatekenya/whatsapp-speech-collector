#!/usr/bin/env bash
# Send the droplet's open review items to the live dashboard. Run on your Mac.
#
#   bash load-review-queue.sh             dry run: shows the numbers, changes nothing
#   bash load-review-queue.sh --apply     show the review queue to supervisors; repeat after each
#                                         ASR batch to add the new items
#   bash load-review-queue.sh --restore   put supervisors back on the previous sample
#
# Only recording and speaker IDs are sent; no names or phone numbers.
set -euo pipefail

MODE="${1:---dry-run}"
case "$MODE" in --dry-run|--apply|--restore) ;; *) echo "Unknown option: $MODE" >&2; exit 2 ;; esac

CONTAINER="whatsapp-speech-collector-postgres-1"
LOADER='php ~/repos/whatsapp-speech-collector/supervision_dashboard/tools/load_review_items.php ~/domains/zazoai.com/public_html/masakhane'

if [[ "$MODE" == "--restore" ]]; then
  ssh hostinger "$LOADER --restore" </dev/null
  exit
fi

# The last line, END plus the row count, lets the loader reject a list that was cut short.
SQL="BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
COPY (SELECT recording_id, participant_id, MIN(priority) AS priority, STRING_AGG(DISTINCT rule, ' ') AS rules
      FROM review_items WHERE status = 'open' GROUP BY recording_id, participant_id ORDER BY 3, 1)
  TO STDOUT WITH (FORMAT CSV, HEADER TRUE);
COPY (SELECT 'END', COUNT(DISTINCT recording_id) FROM review_items WHERE status = 'open') TO STDOUT WITH (FORMAT CSV);
COMMIT;"
ssh di-droplet "docker exec -i $CONTAINER sh -c 'psql -X -q -v ON_ERROR_STOP=1 -U \"\$POSTGRES_USER\" -d \"\$POSTGRES_DB\"'" <<<"$SQL" |
  ssh hostinger "$LOADER $MODE"
