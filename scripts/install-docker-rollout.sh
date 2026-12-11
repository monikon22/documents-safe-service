#!/usr/bin/env bash
# Installs the docker-rollout Docker CLI plugin (wowu/docker-rollout), pinned.
#
#   scripts/install-docker-rollout.sh
#
# The plugin is one POSIX shell script. It is fetched from the tagged release
# (never from the moving main branch) and checked against a SHA-256 that is
# pinned below. The file lands in ${DOCKER_CONFIG:-~/.docker}/cli-plugins/.
# Running it again changes nothing when the right file is already there.
#
# To move to another version: review the new script, change the three
# constants together (version, URL follows it, checksum) and commit them.
#
# Exit codes: 0 installed or already current, 1 download, checksum or install
# problem, 2 missing tool.
set -Eeuo pipefail

ROLLOUT_VERSION="v0.14"
# sha256 of the script at the tag above (downloaded once and pinned).
ROLLOUT_SHA256="cdeaba6ae9eee3b0b606286e585bbda6787283d801a6ad6d9b9d2bc347fda05b"
ROLLOUT_URL="https://raw.githubusercontent.com/wowu/docker-rollout/${ROLLOUT_VERSION}/docker-rollout"

plugin_dir="${DOCKER_CONFIG:-$HOME/.docker}/cli-plugins"
plugin="$plugin_dir/docker-rollout"

die() {
    echo "install-docker-rollout: $*" >&2
    exit "${2:-1}"
}

for tool in curl sha256sum install; do
    command -v "$tool" >/dev/null 2>&1 || die "'$tool' is required" 2
done

sha_of() { sha256sum "$1" | cut -d' ' -f1; }

if [[ -f "$plugin" && "$(sha_of "$plugin")" == "$ROLLOUT_SHA256" ]]; then
    echo "docker-rollout $ROLLOUT_VERSION is already installed: $plugin"
else
    tmp="$(mktemp)"
    trap 'rm -f "$tmp"' EXIT

    echo "Downloading docker-rollout $ROLLOUT_VERSION"
    curl --fail --silent --show-error --location --retry 3 --max-time 60 \
        --output "$tmp" "$ROLLOUT_URL" || die "download failed: $ROLLOUT_URL"

    actual="$(sha_of "$tmp")"
    if [[ "$actual" != "$ROLLOUT_SHA256" ]]; then
        die "checksum mismatch for $ROLLOUT_URL (expected $ROLLOUT_SHA256, got $actual); nothing installed"
    fi

    mkdir -p "$plugin_dir"
    install -m 0755 "$tmp" "$plugin" || die "cannot write $plugin"
    echo "Installed $plugin"
fi

# The plugin answers to its own --version: that is what deploy.sh checks.
docker rollout --version || die "installed, but 'docker rollout --version' fails (is Docker installed?)"
