#!/bin/bash
# Start what Behat drives, without Docker: the runner's own Chrome through its own chromedriver
# (port 4444) and PHP's built-in web server for the Behat site (localhost:8000).
#
#   bash start-behat-browser.sh <moodle dir>
#
# moodle-plugin-ci would start Selenium as a container, selenium/standalone-chrome:4 from Docker
# Hub. On 16.12.2026 Docker Hub refused even anonymous pulls ("unauthorized: incorrect username or
# password"), so that path depends on a registry this job does not need: the GitHub runner image
# ships Google Chrome with the matching chromedriver ($CHROMEWEBDRIVER). Moodle's Behat talks to
# chromedriver directly (W3C WebDriver); the profile's capabilities come from
# MOODLE_BEHAT_CHROME_CAPABILITIES and MOODLE_BEHAT_WDHOST at install time.
#
# Call moodle-plugin-ci behat afterwards with MOODLE_START_BEHAT_SERVERS=NO, so it does not try to
# start its own. Logs: /tmp/chromedriver.log, /tmp/behat-web.log.

set -u
MOODLE=${1:?usage: start-behat-browser.sh <moodle dir>}
PUBLIC=$MOODLE
[ -d "$MOODLE/public" ] && PUBLIC="$MOODLE/public"

DRIVER=''
for candidate in "${CHROMEWEBDRIVER:-}/chromedriver" "$(command -v chromedriver 2>/dev/null)"; do
    if [ -x "$candidate" ]; then
        DRIVER=$candidate
        break
    fi
done
if [ -z "$DRIVER" ]; then
    echo "::error::No chromedriver on this runner (CHROMEWEBDRIVER='${CHROMEWEBDRIVER:-}', none on PATH)."
    exit 1
fi
echo "chromedriver: $DRIVER ($("$DRIVER" --version 2>/dev/null | head -n 1))"
echo "chrome: $(google-chrome --version 2>/dev/null || echo 'google-chrome not on PATH')"

"$DRIVER" --port=4444 > /tmp/chromedriver.log 2>&1 &
(cd "$MOODLE" && php -S localhost:8000 -t "$PUBLIC" > /tmp/behat-web.log 2>&1 &)

up() { curl -s -o /dev/null -m 5 "$1"; }
waited=0
until up http://localhost:4444/status && up http://localhost:8000/; do
    if [ "$waited" -ge 60 ]; then
        echo "::error::chromedriver or the web server did not come up within 60s"
        # The web log holds request URLs (sesskeys): only through the redaction, fail closed.
        bash "$(dirname "$0")/show-redacted.sh" -n 20 /tmp/chromedriver.log /tmp/behat-web.log
        exit 1
    fi
    sleep 1
    waited=$((waited + 1))
done
echo "chromedriver on :4444 and the Behat web server on :8000 up after ${waited}s"
