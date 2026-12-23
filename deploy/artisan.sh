#!/bin/sh
# Runs an artisan command as the app's own user, for example: packo-artisan packo:company
cd /srv/packo/current && exec runuser -u packo -- /usr/local/bin/php artisan "$@"
