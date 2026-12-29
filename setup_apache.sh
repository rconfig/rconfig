#! /bin/sh

# This script is used to setup apache for the project
# RCONFIG_ETC_DIR is for the test suite only
ETC_DIR=${RCONFIG_ETC_DIR:-/etc}
if [ -f $ETC_DIR/redhat-release ]; then  HTTPDDIR=$ETC_DIR/httpd/conf.d; WEB_USER=apache; fi;
if [ -f $ETC_DIR/lsb-release ]; then  HTTPDDIR=$ETC_DIR/apache2/sites-enabled; WEB_USER=www-data; fi;
# Write the site configuration into Apache's own folder as a regular file owned by root. Never link it from the app
# folder: the web user owned that folder in older versions, and Apache loads its configuration as root.
# An existing file is kept. A link left by an older version is replaced by a copy of what it points to, read as the web
# user so root never copies a file the web user cannot read. Otherwise rconfig-vhost.conf.dist is rendered: ServerName is
# this host's FQDN, and ServerAlias lists its IPv4 addresses so the app still opens by IP.
VHOST_FILE=$HTTPDDIR/rconfig-vhost.conf
if [ -L "$VHOST_FILE" ] || [ ! -f "$VHOST_FILE" ]; then
    RENDERED=$(mktemp)
    if [ -f "$VHOST_FILE" ]; then sudo -u "$WEB_USER" cat "$VHOST_FILE" > "$RENDERED"; fi
    if [ ! -s "$RENDERED" ]; then
        SERVERNAME=$(hostname -f 2>/dev/null); [ -n "$SERVERNAME" ] || SERVERNAME=$(hostname)
        SERVER_IPS=$(ip -o -4 addr show scope global 2>/dev/null | awk '{ split($4, a, "/"); print a[1] }')
        [ -n "$SERVER_IPS" ] || SERVER_IPS=$(hostname -I 2>/dev/null | tr ' ' '\n')
        SERVER_IPS=$(printf '%s\n' "$SERVER_IPS" | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' | grep -v '^127\.' | head -n 5 | tr '\n' ' ' | sed 's/ *$//')
        [ -n "$SERVER_IPS" ] || SERVER_IPS=$SERVERNAME
        sed -e "s+PWD+$PWD+g" -e "s+ServerName YourServerName+ServerName $SERVERNAME+" -e "s+ServerAlias YourServerName+ServerAlias $SERVER_IPS+" "$PWD/rconfig-vhost.conf.dist" > "$RENDERED"
    fi
    sudo cp --remove-destination "$RENDERED" "$VHOST_FILE"
    rm -f "$RENDERED"
fi
sudo chown root:root "$VHOST_FILE"
sudo chmod 0644 "$VHOST_FILE"
if [ -f $HTTPDDIR/000-default.conf ]; then unlink $HTTPDDIR/000-default.conf; fi;
# Root owns the code. The web user owns only storage, bootstrap/cache and .env.
if ! sudo bash "$PWD/setup_permissions.sh"; then
    echo "ERROR: could not set the file owners, see above. Fix the error and run this script again." >&2
    exit 1
fi
if [ -f $ETC_DIR/redhat-release ]; then systemctl restart httpd; fi;
if [ -f $ETC_DIR/lsb-release ]; then service apache2 restart; fi;
if [ -f $ETC_DIR/lsb-release ]; then sudo a2enmod rewrite; fi;
if [ -f $ETC_DIR/redhat-release ]; then httpd -S; fi;
if [ -f $ETC_DIR/lsb-release ]; then apachectl -S; fi;
# Run the rConfig Apache Security Check. It fixes what it safely can and changes nothing when
# /etc/rconfig/skip-apache-hardening exists. Downloaded first so a cut-off download never runs; never fails the install.
CHECK_URL=https://dl.rconfig.com/downloads/rconfig-apache-check.sh
CHECK_FILE=$(mktemp)
if curl -fsSL "$CHECK_URL" -o "$CHECK_FILE"; then
    sudo bash "$CHECK_FILE" --yes --respect-optout
    CHECK_STATUS=$?
else
    CHECK_STATUS="download failed"
fi
rm -f "$CHECK_FILE"
if [ "$CHECK_STATUS" != 0 ]; then
    echo "WARNING: the rConfig Apache Security Check did not finish cleanly ($CHECK_STATUS). The install carries on." >&2
    echo "WARNING: Review it with: curl -fsSL $CHECK_URL | sudo bash -s -- --check" >&2
    echo "WARNING: Apply its fixes with: curl -fsSL $CHECK_URL | sudo bash" >&2
fi
