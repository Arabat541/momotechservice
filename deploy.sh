#!/bin/bash
# Script de déploiement pour Hostinger
# Usage: cd ~/domains/momotechservice.com/app_laravel && bash deploy.sh

set -e

echo "=== Déploiement MOMO TECH SERVICE ==="

# Sauvegarde la base dans ~/backups. Échoue si le fichier n'est pas complet.
sauvegarder() {
    echo ">> Sauvegarde base de données..."
    local nom user pass outil fichier
    nom=$(php artisan tinker --execute="echo config('database.connections.mysql.database');" 2>/dev/null | tail -1)
    user=$(php artisan tinker --execute="echo config('database.connections.mysql.username');" 2>/dev/null | tail -1)
    pass=$(php artisan tinker --execute="echo config('database.connections.mysql.password');" 2>/dev/null | tail -1)
    if [ -z "$nom" ]; then
        echo "   ERREUR : impossible de lire la config de la base."
        return 1
    fi

    # Les versions récentes de MariaDB n'ont plus que mariadb-dump
    outil=$(command -v mysqldump || command -v mariadb-dump)
    fichier=~/backups/db-$(date +%F-%H%M%S).sql.gz
    mkdir -p ~/backups
    # pipefail : sans lui, seule la réussite de gzip compte. La dernière ligne
    # « Dump completed » n'est écrite que si la sauvegarde est allée au bout.
    if ! (set -o pipefail; "$outil" -u "$user" -p"$pass" "$nom" | gzip > "$fichier") \
        || ! gzip -dc "$fichier" | tail -n 5 | grep -q "Dump completed"; then
        rm -f "$fichier"
        echo "   ERREUR : la sauvegarde a échoué ou est incomplète."
        return 1
    fi

    # Ne garder que les 14 dernières sauvegardes
    ls -t ~/backups/db-*.sql.gz | tail -n +15 | xargs -r rm --
    echo "   Sauvegarde OK : $fichier ($(du -h "$fichier" | cut -f1))"
}

# ── Phase 1 : pull (bash lit l'ANCIEN script) ──────────────────────────────
if [ "$1" != "--post-pull" ]; then

    # Un site déjà en maintenance (déploiement précédent interrompu) doit y rester
    # en cas d'échec : son code et sa base ne vont peut-être plus ensemble.
    deja_en_maintenance=non
    if [ -f storage/framework/down ]; then deja_en_maintenance=oui; fi

    # Mode maintenance AVANT la sauvegarde et le pull
    echo ">> Maintenance ON..."
    php artisan down --retry=60

    # Sauvegarder avant de changer quoi que ce soit : en cas d'échec, rien n'a bougé
    if ! sauvegarder; then
        if [ "$deja_en_maintenance" = non ]; then
            php artisan up
            echo "=== Déploiement annulé : rien n'a changé, le site est de nouveau en ligne. ==="
        else
            echo "=== Déploiement annulé : rien n'a changé, le site reste en maintenance. ==="
        fi
        exit 1
    fi

    # Pull les derniers changements
    echo ">> Git pull..."
    git pull origin main

    # Relancer le script fraîchement mis à jour pour la phase post-pull.
    # 'exec' remplace le processus bash actuel → le NOUVEAU deploy.sh est lu.
    echo ">> Relance avec le script mis à jour..."
    exec bash "$0" --post-pull --sauvegarde-faite

fi

# ── Phase 2 : post-pull (bash lit le NOUVEAU script) ──────────────────────

# Lancé par une ancienne version de ce script, qui ne sauvegardait pas avant le pull
if [ "$2" != "--sauvegarde-faite" ] && ! sauvegarder; then
    echo "=== Déploiement arrêté avant les migrations : la base n'a pas changé, le site reste en maintenance. ==="
    echo "    Corrigez la sauvegarde, puis relancez : bash deploy.sh"
    exit 1
fi

# 1. Installer les dépendances (sans dev)
echo ">> Composer install..."
php composer.phar install --no-dev --optimize-autoloader --no-interaction

# 2. Migrations
echo ">> Migrations..."
php artisan migrate --force

# 3. Vider et reconstruire les caches
echo ">> Cache clear & rebuild..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 4. Copier les assets publics vers public_html
echo ">> Sync public assets..."
cp -f public/.htaccess ../public_html/.htaccess 2>/dev/null || true

# 5. Sync images
echo ">> Sync images..."
mkdir -p ../public_html/images
cp -rf public/images/* ../public_html/images/ 2>/dev/null || true

# 6. Sync assets front auto-hébergés (Tailwind, FontAwesome, Alpine, JsBarcode, QRCode.js)
echo ">> Sync vendor assets..."
mkdir -p ../public_html/vendor
cp -rf public/vendor/* ../public_html/vendor/ 2>/dev/null || true

# 7. Remettre en ligne
echo ">> Maintenance OFF..."
php artisan up

echo "=== Déploiement terminé ! ==="
