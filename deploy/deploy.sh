#!/bin/bash
# Deploie le plugin Jeefather sur une box Jeedom (SSH/SCP).
# Usage :
#   JEEDOM_HOST=<IP_BOX> JEEDOM_USER=root ./deploy/deploy.sh
#   JEEDOM_HOST=<IP_BOX> DOCKER_CONTAINER=jeedom ./deploy/deploy.sh   (Jeedom en Docker)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"          # racine du plugin (jeefather)
# charge .env local (gitignore, jamais commite) si present : JEEDOM_HOST, etc.
if [ -f "$ROOT/.env" ]; then set -a; . "$ROOT/.env"; set +a; fi
PLUGIN_ID="jeefather"
JEEDOM_HOST="${JEEDOM_HOST:? renseigne JEEDOM_HOST (IP/hostname de la box)}"
JEEDOM_USER="${JEEDOM_USER:-root}"
PLUGIN_PATH="${PLUGIN_PATH:-/var/www/html/plugins}"
DOCKER_CONTAINER="${DOCKER_CONTAINER:-}"
SSH_KEY="${SSH_KEY:-}"

SSH_OPTS=(-o BatchMode=yes -o StrictHostKeyChecking=accept-new)
SCP_OPTS=(-o BatchMode=yes -o StrictHostKeyChecking=accept-new)
[ -n "$SSH_KEY" ] && SSH_OPTS+=(-i "$SSH_KEY") && SCP_OPTS+=(-i "$SSH_KEY")

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

echo "==> Preparation du paquet"
mkdir -p "$TMP/$PLUGIN_ID"
(cd "$ROOT" && find . -type f \
	-not -path './tests/*' -not -path './deploy/*' -not -path './.git/*' -not -name '.gitignore' -not -name '.env*' \
	-exec cp --parents {} "$TMP/$PLUGIN_ID/" \;)
tar -czf "$TMP/jeefather.tgz" -C "$TMP" "$PLUGIN_ID"

echo "==> Transfert vers ${JEEDOM_USER}@${JEEDOM_HOST}"
scp "${SCP_OPTS[@]}" "$TMP/jeefather.tgz" "${JEEDOM_USER}@${JEEDOM_HOST}:/tmp/jeefather.tgz"

run_remote() {
	local cmd="$1"
	if [ -n "$DOCKER_CONTAINER" ]; then
		cmd="docker exec $DOCKER_CONTAINER sh -c '$cmd'"
	fi
	ssh "${SSH_OPTS[@]}" "${JEEDOM_USER}@${JEEDOM_HOST}" "$cmd"
}

echo "==> Deploiement dans $PLUGIN_PATH/$PLUGIN_ID"
run_remote "
set -e
cd '$PLUGIN_PATH'
# Deploiement ATOMIQUE : extraction dans un dossier de staging HORS de plugins/
# (un .old/.new dans plugins/ serait re-scanne comme un plugin), puis swap par mv.
# Necessaire : un tar -xzf direct apres le mv de l'ancien laisse plugins/jeefather
# absent pendant plusieurs secondes -> le cron jeefather::pullCron plante avec
# 'Classe ou fonction non trouvee' si le moteur de taches tombe dans cette fenetre.
mkdir -p /var/www/html/.plugin-backups
rm -rf /var/www/html/.plugin-backups/${PLUGIN_ID}.new
mkdir -p /var/www/html/.plugin-backups/${PLUGIN_ID}.new
tar -xzf /tmp/jeefather.tgz -C /var/www/html/.plugin-backups/${PLUGIN_ID}.new
chown -R www-data:www-data /var/www/html/.plugin-backups/${PLUGIN_ID}.new/$PLUGIN_ID 2>/dev/null || true
chmod -R 755 /var/www/html/.plugin-backups/${PLUGIN_ID}.new/$PLUGIN_ID
rm -rf /var/www/html/.plugin-backups/${PLUGIN_ID}.old
[ -d '$PLUGIN_ID' ] && mv '$PLUGIN_ID' /var/www/html/.plugin-backups/${PLUGIN_ID}.old
mv /var/www/html/.plugin-backups/${PLUGIN_ID}.new/$PLUGIN_ID '$PLUGIN_PATH/$PLUGIN_ID'
rm -rf /var/www/html/.plugin-backups/${PLUGIN_ID}.new
find '$PLUGIN_PATH/$PLUGIN_ID' \( -name "*.php" -o -name "*.html" \) -exec php -l {} \;
# PAS de vidage du cache Jeedom : /tmp/jeedom/cache contient les valeurs courantes des
# commandes (value/valueDate/collectDate) ; le vider rend tous les widgets vides.
# (ligne /var/www/html/cache supprimée aussi : inutile et risquée)
rm -f /tmp/jeefather.tgz
echo '--- contenu deploye ---'
ls -la '$PLUGIN_PATH/$PLUGIN_ID'
"

echo
echo "==> OK. Etapes suivantes dans Jeedom :"
echo "    1. Plugins > Gestion des plugins : ouvrir 'Jeefather'."
echo "    2. Renseigner email + mot de passe du compte Grainfather, tester le login."
echo "    3. Creer un equipement, verifier dashboard et logs 'jeefather'."
