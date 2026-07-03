#!/bin/bash
# restart_gateway.sh — Restart the OpenClaw gateway from any context (PHP, cron, etc.)
# Works even without D-Bus session variables by setting them explicitly.

export XDG_RUNTIME_DIR="/run/user/1000"
export DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/1000/bus"

systemctl --user restart openclaw-gateway.service 2>&1
