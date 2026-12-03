#!/bin/sh
# Plays Loopline, the CRM, and makes something go wrong every few minutes, always in the same order: a token revoked
# early, an HTML error page, an answer slower than the shop's timeout, a failure, an answer lost once the contact is saved.
(
    while true; do
        for fault in revoke-tokens html "slow --seconds=3" 500 lost-answer; do
            sleep 240
            # shellcheck disable=SC2086 # the fault's options are separate arguments
            php vendor/bin/testtrack fail loopline $fault
        done
    done
) &

exec php vendor/bin/testtrack serve --host=0.0.0.0
