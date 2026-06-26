#!/bin/bash
cd "$(dirname "$0")/backend"
echo "Restarting queue workers..."
pkill -f 'queue:work' 2>/dev/null
sleep 1
setsid php artisan queue:work --queue=default --sleep=1 --tries=3 --backoff=3 --timeout=1200 < /dev/null > /tmp/queue-worker1.log 2>&1 &
setsid php artisan queue:work --queue=default --sleep=1 --tries=3 --backoff=3 --timeout=1200 < /dev/null > /tmp/queue-worker2.log 2>&1 &
echo "Workers started. Check: pgrep -fa 'queue:work'"
