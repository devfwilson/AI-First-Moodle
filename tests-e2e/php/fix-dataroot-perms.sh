#!/bin/bash
set -euo pipefail
chown -R daemon:daemon /bitnami/moodledata
find /bitnami/moodledata -type d -exec chmod 02775 {} +
find /bitnami/moodledata -type f -exec chmod 0664 {} +
ls -lad /bitnami/moodledata /bitnami/moodledata/sessions
su -s /bin/bash daemon -c 'touch /bitnami/moodledata/sessions/.e2e && rm -f /bitnami/moodledata/sessions/.e2e && echo OK'
