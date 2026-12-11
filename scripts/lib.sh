#!/usr/bin/env bash
# Shared helpers. Sourced by the other scripts; not executable on its own.

# read_var <env-file> <NAME>: value of the last NAME=... line, without
# surrounding quotes or CR. Prints nothing when the variable is absent.
read_var() {
    local file="$1" name="$2"
    { grep -E "^${name}=" "$file" 2>/dev/null || true; } \
        | tail -n 1 | cut -d= -f2- | tr -d '\r' \
        | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'\$//"
}

# companion_file <env-file> [default]: path of the optional companion env file
# (APP_ENV_FILE_LOCAL in the env file, else the default), resolved next to the
# env file. Prints nothing when none is configured.
companion_file() {
    local file="$1" default="${2:-}" name
    name="$(read_var "$file" APP_ENV_FILE_LOCAL)"
    name="${name:-$default}"
    [[ -n "$name" ]] || return 0
    if [[ "$name" == /* || "$(dirname "$file")" == "." ]]; then
        printf '%s' "$name"
    else
        printf '%s/%s' "$(dirname "$file")" "$name"
    fi
}

# env_value <env-file> <NAME>: the exported shell variable when it is set and
# not empty (Compose gives the shell the same priority), else the value from
# the env file.
env_value() {
    local file="$1" name="$2"
    if [[ -n "${!name:-}" ]]; then
        printf '%s' "${!name}"
    else
        read_var "$file" "$name"
    fi
}
