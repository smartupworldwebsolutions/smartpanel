#!/usr/bin/env bash
# Note: if smartpanel.service is enabled, systemd restarts the panel; use: sudo systemctl stop smartpanel
if [ -f /tmp/smartpanel-8090.pid ]; then kill "$(cat /tmp/smartpanel-8090.pid)" 2>/dev/null || true; fi
pkill -f "php -S 127.0.0.1:8090" 2>/dev/null || true
rm -f /tmp/smartpanel-8090.pid
