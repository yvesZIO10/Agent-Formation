#!/bin/sh

echo "Starting Avatawork Cron Runner loop..."

while true; do
    # Record start time
    start_time=$(date +%s)
    
    # Run cron
    php /var/www/html/cron.php > /dev/stdout 2>&1
    
    # Calculate sleep duration to align close to 60-second intervals
    end_time=$(date +%s)
    elapsed=$((end_time - start_time))
    sleep_time=$((60 - elapsed))
    
    if [ $sleep_time -gt 0 ]; then
        sleep $sleep_time
    else
        sleep 1
    fi
done
