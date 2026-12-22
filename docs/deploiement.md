# Déploiement MySQL/MariaDB et PHP-FPM

Ce guide décrit une mise en service contrôlée. Le code de la session présente une API PHP/PDO indépendante de framework, testée en SQLite ; **la connexion et le schéma MySQL n’ont pas pu être testés sur un serveur MySQL dans ce bac à sable**. À valider d’abord sur une instance MariaDB de préproduction, avant toute ouverture au restaurant.

## 1. Prérequis du serveur

- PHP **8.1+ FPM**, avec `pdo_mysql`, `pdo_sqlite`, `mbstring`, `fileinfo` ; Node 18 n’est nécessaire que pour le pont local `server.mjs`, pas pour PHP-FPM.
- MySQL 8+ ou MariaDB 10.6+, Nginx, TLS/HTTPS ; DNS configuré pour le domaine du restaurant.
- Déployer le projet de manière que la **racine du site soit uniquement `public/`**. Le code source, `.env`, `storage/` et les sauvegardes ne doivent pas être dans la racine exposée par HTTP.

Vérifier les extensions avec `php-fpm8.3 -i | grep -E 'PDO drivers|pdo_mysql|mbstring|fileinfo'` (adapter la version du paquet). Installer/activer les extensions avec le gestionnaire de paquets de la distribution.

## 2. Base et accès MySQL

Exemple MariaDB (remplacer le mot de passe par un secret fort et propre à l’environnement) :

```sql
CREATE DATABASE omega3 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'omega_app'@'localhost' IDENTIFIED BY 'CHOISIR_UN_SECRET_FORT';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES
  ON omega3.* TO 'omega_app'@'localhost';
FLUSH PRIVILEGES;
```

L’application crée le schéma métier au premier appel API si les tables ne sont pas présentes ; **elle n’efface pas les tables existantes**. Mettre `.env.example` à la racine du projet et renseigner la connexion réelle. Encoder les caractères spéciaux du nom d’utilisateur et du mot de passe dans `DATABASE_URL` selon la syntaxe URL (`@` → `%40`, par exemple).

```dotenv
DATABASE_URL=mysql://omega_app:VOTRE_SECRET_URL_ENCODE@127.0.0.1:3306/omega3?charset=utf8mb4
APP_ENV=production
APP_URL=https://menu.votre-domaine.ma
ADMIN_EMAIL=admin@votre-domaine.ma
ADMIN_PASSWORD=VOTRE_SECRET_ALEATOIRE_D_AU_MOINS_16_CARACTERES
SESSION_SECURE=true
```

Le chargeur lit le fichier `.env` à la racine du dépôt si PHP-FPM n’a pas déjà défini une variable. Restreindre les permissions et ne pas le versionner :

```sh
chmod 640 .env
# Le compte PHP-FPM doit pouvoir lire .env et écrire dans ce dossier.
```

PHP-FPM exige par ailleurs le droit d’écriture sur `/var/lib/php/sessions` (chemin propre à la distribution) et sur `storage/uploads/`. Les photos sont écrites dans ce dernier dossier ; la base de production est MySQL, pas SQLite.

## 3. Nginx

Adapter la racine, le nom de domaine et le socket FPM. Rediriger le HTTP vers HTTPS et installer un certificat TLS (par exemple avec Certbot) avant les essais de sessions sécurisées.

```nginx
server {
    listen 443 ssl http2;
    server_name menu.votre-domaine.ma;
    root /var/www/omega3/public;
    index index.php;
    client_max_body_size 9m;

    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "same-origin" always;
    add_header X-Frame-Options "SAMEORIGIN" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTPS on;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location ~ /\. { deny all; }
}
```

Ne pas placer un autre alias public sur `storage/`. Les photos `/uploads/{identifiant aléatoire}` sont servies par le routeur PHP, qui vérifie le nom avant de lire le fichier.

## 4. Premier lancement, équipe et vérifications

1. Charger la configuration, recharger PHP-FPM/Nginx, vérifier `/api/health` et la page d’accueil HTTPS.
2. Se connecter à `/admin` avec le compte administrateur configuré. Ajouter les comptes caisse **individuels** dans **Équipe** ; seule cette page nécessite une session admin, les comptes caisse ne peuvent pas administrer le restaurant. Remplacer le mot de passe d’installation par défaut si l’application a été initialisée en développement.
3. Ajouter seulement les photos réellement fournies par le restaurant et confirmer descriptions, ingrédients et allergènes. Sans photo validée, la carte montre explicitement un dessin abstrait « photo à venir ».
4. Vérifier chaque prix/catégorie, puis effectuer une commande de préproduction à la table 3 avec `2 × Soupe OMEGA3` et `1 × Salade Saumon` : `160 DH`. Contrôler la caisse, valider, marquer payée, imprimer et actualiser les pages.
5. Planifier les sauvegardes MySQL **et** du dossier `storage/uploads/`, et essayer une restauration. Ne lancez les tests d’intégration qu’avec leur base éphémère : `php tests/http-smoke.php` utilise un port local et une nouvelle SQLite qu’il supprime à la fin.

Les rôles administrateur/caisse et le service de commande sont en place. Le produit ne comprend pas de paiement en ligne, de terminal bancaire, de restauration des commandes en mode hors ligne, de MFA ni d’infrastructure de notifications push. Avant l’exploitation publique, faire vérifier TLS, politique de sauvegarde, secrets, comptes et procédure de support par le responsable technique du restaurant.
