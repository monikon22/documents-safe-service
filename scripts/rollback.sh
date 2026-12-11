#!/usr/bin/env bash
# Rolls production back to an earlier release.
#
#   scripts/rollback.sh TAG=<release tag or commit SHA>
#   scripts/rollback.sh <release tag or commit SHA>
#
# Run it through `make production-rollback TAG=...`. It is the same procedure
# as a deployment (scripts/deploy.sh): pull the immutable image, check that it
# belongs to the requested release, roll `app` over with the health-gated
# rollout, recreate scheduler and queue-worker, verify, record the release.
# Volumes and data stay as they are.
#
# THE DATABASE IS NOT ROLLED BACK. The older code runs against the schema the
# newer release migrated to. That works when every migration was backward
# compatible (expand and contract). It does not when a release dropped or
# renamed something the older code still uses: then restore the schema by hand
# (a database backup, or a new forward migration) before or right after the
# rollback. Exit codes are the ones of deploy.sh.
set -Eeuo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

tag=""
for arg in "$@"; do
    case "$arg" in
        TAG=*) tag="${arg#TAG=}" ;;
        -h | --help)
            sed -n '2,/^set -Eeuo/p' "${BASH_SOURCE[0]}" | sed -e '$d' -e 's/^# \{0,1\}//'
            exit 0
            ;;
        -*) echo "rollback.sh: unknown option '$arg'" >&2; exit 2 ;;
        *) tag="$arg" ;;
    esac
done

if [[ -z "$tag" ]]; then
    echo "rollback.sh: a release tag or commit SHA is required (TAG=<tag>)" >&2
    exit 2
fi

state_dir="${DEPLOY_STATE_DIR:-.deploy}"
if [[ -f "$state_dir/releases.log" ]]; then
    if grep -qE " tag=${tag//./\\.} " "$state_dir/releases.log"; then
        echo "rollback: $tag was deployed from this host before"
    else
        echo "rollback: warning: $tag is not in $state_dir/releases.log (taking it from the registry)" >&2
    fi
fi
echo "rollback: database migrations are NOT rolled back; the schema must stay compatible with $tag" >&2

exec bash scripts/deploy.sh --rollback "$tag"
