# shellcheck shell=bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# ports <folder "deploy">: some rented machines keep 127.0.0.2:443 for a program of their own, so port 443 of all
# addresses is refused there for good. Only there, the stack gets it on the addresses the tests use: this machine,
# and the two that stack.sh gives itself later for its visitors.
ports() {
    grep -Fq '127.0.0.2:443' <<<"$(ss -tln)" || return 0
    echo "127.0.0.2:443 is taken: port 443 of single addresses in $1"
    sudo -n sysctl -qw net.ipv4.ip_nonlocal_bind=1 net.ipv6.ip_nonlocal_bind=1
    sed -i "s/^      - '443:443'\$/      - '127.0.0.1:443:443'\n      - '198.51.100.1:443:443'\n      - '[2001:db8::1]:443:443'/" "$1/docker/compose.yaml" "$1/edge/compose.yaml"
}
