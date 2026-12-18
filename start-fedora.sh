#!/bin/bash

cd "$(dirname "$0")"

# Usage: ensure_command <command> <dnf-package>
ensure_command(){
    local cmd=$1
    local pkg=$2

    if ! command -v "$cmd" &>/dev/null; then

        echo "$cmd not found. Installing $pkg via dnf..."

        # Fedora's own repositories have PHP (8.4 on Fedora 43, 8.5 on 44 and 45), the extensions PHP-CLI needs are
        # installed by core/updateini.php afterwards, as php-<extension> packages.
        sudo dnf install -y -q "$pkg"

        if ! command -v "$cmd" &>/dev/null; then
            echo "Error: $pkg installation failed."
            exit 1
        fi

        echo "$pkg installed successfully."
    fi
}

if ! command -v dnf &>/dev/null; then
    echo "Error: dnf was not found, this start script is for Fedora and other dnf based distributions."
    exit 1
fi

while true; do
    if [ -f "cli.php" ]; then
        # cli.php exists - ensure PHP is available, then run it
        # php-cli, not php: the php package is the one for web servers (php-fpm).
        ensure_command php php-cli

        php core/updateini.php
        if [ $? -ne 0 ]; then
            echo "Failed to set up settings"
            break
        fi

        # Relative to this folder (the cd above), so new windows can start it whichever way this script was started.
        LAUNCHER_SCRIPT="./$(basename "$0")" php cli.php "$@"
        code=$?

        if [ $code -ne 5 ]; then
            echo "Exit code: $code"
            break
        fi
        echo "Restarting..."

    else
        # cli.php not found, download PHP-CLI and retry
        ensure_command curl curl
        ensure_command unzip unzip

        echo "Downloading PHP-CLI..."
        curl -L -o latest.zip "https://files.tomgriffiths.net/php-cli/updates/latest.zip"

        echo "Installing PHP-CLI..."
        unzip -o latest.zip -d .
        rm -f latest.zip
        # Loop back to the top (retry) to check for cli.php again
    fi

# exit is on the same line as done so bash reads it before running the loop: a PHP-CLI update rewrites
# this file while it runs, and without it bash would carry on reading the new file from the old position.
done; exit
