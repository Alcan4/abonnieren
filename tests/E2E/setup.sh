#!/bin/sh
# Prepares a freshly installed, disposable Nextcloud for run.py.
set -eu
cd "$1"
occ() { php occ "$@"; }
occ config:system:set mail_smtpmode --value smtp
occ config:system:set mail_smtphost --value 127.0.0.1
occ config:system:set mail_smtpport --value "$3" --type integer
occ config:system:set mail_from_address --value cloud
occ config:system:set mail_domain --value example.org
occ config:system:set trusted_domains 1 --value "127.0.0.1:$2"
occ config:system:set ratelimit.protection.enabled --value false --type boolean
occ config:app:set core backgroundjobs_mode --value cron
for user in alice bob carol; do
	OC_PASS=Test-pass-12345 php occ user:add --password-from-env "$user"
	occ user:setting "$user" settings email "$user@example.org"
done
occ user:setting bob core lang de
occ user:setting bob core timezone Europe/Berlin
