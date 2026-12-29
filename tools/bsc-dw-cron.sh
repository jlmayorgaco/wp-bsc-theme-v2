#!/bin/sh
# Run from a private service account with its own environment, outside the web request.
set -eu
umask 077
: "${BSC_DW_WP_PATH:?WordPress path required}"
: "${BSC_DW_WP_USER:?WP operator required}"
export TZ=America/Bogota
warehouse() {
    wp --path="$BSC_DW_WP_PATH" --user="$BSC_DW_WP_USER" bsc-dw "$@"
}
case "${1:-}" in
    sync|stock) warehouse "$1" --apply ;;
    nightly)
        # GNU date. Extend coverage first, then revisit the last 90 complete business days.
        warehouse sync --apply
        warehouse load --from="$(date -d '90 days ago' +%F)" --to="$(date -d yesterday +%F)" --apply
        warehouse publish --apply
        ;;
    monthly)
        warehouse rebuild --apply
        warehouse sync --apply
        warehouse publish --apply
        ;;
    status) warehouse status ;;
    *) echo 'Uso: bsc-dw-cron.sh sync|stock|nightly|monthly|status' >&2; exit 2 ;;
esac
