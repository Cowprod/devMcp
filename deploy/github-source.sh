#!/bin/sh
# Shared by the central updaters: read a possibly private GitHub repository
# with the SSH identity of the devmcp service, and hand the installed
# revision over to the agents. Source this file; it runs nothing by itself.
devmcp_source_ssh=git@github.com:Cowprod/devMcp.git
devmcp_source_dir=/var/lib/devmcp-source
devmcp_source_status=/run/devmcp-update-source

# Fetch main into refs/remotes/origin/main of the given checkout. The origin
# URL is left alone: several installers verify it.
devmcp_source_fetch() {
    if GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='/usr/sbin/runuser -u devmcp -- /usr/bin/ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=10' \
        git -C "$1" fetch --no-tags "$devmcp_source_ssh" +refs/heads/main:refs/remotes/origin/main; then
        printf 'ssh\n' > "$devmcp_source_status"
    else
        echo 'GitHub SSH source unavailable; trying anonymous HTTPS' >&2
        GIT_TERMINAL_PROMPT=0 git -C "$1" fetch --no-tags origin main || return 1
        printf 'anonymous\n' > "$devmcp_source_status"
    fi
    chmod 644 "$devmcp_source_status"
}

# Publish the installed main branch as one Git bundle. PHP-FPM only serves it
# to authenticated agents and to holders of a valid enrollment token.
devmcp_source_publish() {
    install -d -m 0750 -o root -g www-data "$devmcp_source_dir" || return 1
    install -d -m 0755 -o www-data -g www-data "$devmcp_source_dir-served" || return 1
    devmcp_source_revision=$(git -C "$1" rev-parse refs/heads/main) || return 1
    if [ -f "$devmcp_source_dir/main.bundle" ] &&
        [ "$(cat "$devmcp_source_dir/revision" 2>/dev/null)" = "$devmcp_source_revision" ]; then
        return 0
    fi
    devmcp_source_tmp=$(mktemp "$devmcp_source_dir/.main.XXXXXX") || return 1
    if git -C "$1" bundle create --quiet "$devmcp_source_tmp" refs/heads/main &&
        git -C "$1" bundle verify --quiet "$devmcp_source_tmp" &&
        chown root:www-data "$devmcp_source_tmp" && chmod 0640 "$devmcp_source_tmp" &&
        mv -f "$devmcp_source_tmp" "$devmcp_source_dir/main.bundle"; then
        printf '%s\n' "$devmcp_source_revision" > "$devmcp_source_dir/revision"
        chown root:www-data "$devmcp_source_dir/revision"
        chmod 0640 "$devmcp_source_dir/revision"
        return 0
    fi
    rm -f -- "$devmcp_source_tmp"
    return 1
}
