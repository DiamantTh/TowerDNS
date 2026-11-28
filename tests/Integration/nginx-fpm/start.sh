#!/bin/sh
set -eu
php-fpm -t
php-fpm -D
exec nginx -g 'daemon off;'
