# OMEGA 3 CABO · Caisse & menu de table

Interface professionnelle tactile et caisse connectée, à l’identité du restaurant. L’application contient un menu numérique avec les **42 produits et prix transmis** (aucun ingrédient inventé, aucune photo de plat fictive), une sélection de table, un panier transactionnel anti-doublons, une caisse actualisée automatiquement, un historique et une administration des produits, catégories, tables et comptes de caisse distincts.

## Examiner le projet existant

Le dépôt initial `c089d4d` ne contenait qu’un `README.md` de 10 octets, ni application, ni framework, ni API ni données à conserver. La vitrine Vercel, examinée via sa page publiée, propose l’identité OMEGA 3 CABO (Cabo Negro, Tétouan), marine `#001D3D`, océan, or `#D4AF37`, typographies Cormorant Garamond et Inter. La nouvelle application conserve cette direction, mais utilise des illustrations marines abstraites plutôt que de présenter comme authentiques des photos génériques affichées par l’ancienne vitrine. Les descriptions, ingrédients et allergènes restent vides jusqu’à leur validation par le restaurant. Les photos n’apparaissent qu’après téléversement d’une photographie authentique par l’administrateur.

## Essayer immédiatement — bac à sable ou ordinateur

Pré-requis : **Node.js 18+**, PHP **8.1+** (CLI), extensions `pdo_sqlite`, `pdo_mysql`, `mbstring`, `fileinfo`, et une base writable dans `storage/`.

```sh
node server.mjs
```

Ouvrir `http://localhost:8000` (menu tactile), `/caisse` (caisse), ou `/admin` (administration). Lorsque `DATABASE_URL` n’est pas définie, la base SQLite persistante `storage/omega.sqlite` est créée automatiquement avec le menu demandé et douze tables. Elle est ignorée par Git.

**Comptes de présentation (installation locale seulement)**

| Espace | E-mail | Mot de passe |
|---|---|---|
| Administrateur (compte démo) | `admin@omega3cabo.ma` | `Omega3Cabo!2026` |
| Caisse (compte nominatif) | à créer dans **Administration → Équipe** | mot de passe choisi par l’administrateur |

Un compte administrateur peut ouvrir la caisse. Pour travailler avec des rôles séparés, créez depuis **Administration → Équipe** un compte caisse individuel, puis connectez-le à `/caisse`.

> Changez le mot de passe de présentation dans **Administration → Commandes → Modifier le mot de passe** avant tout usage extérieur. Créez les comptes caisse individuels depuis **Administration → Équipe** ; ils ont accès à `/caisse`, mais pas au panneau administrateur. Pour un nouveau restaurant réel, définissez `ADMIN_EMAIL` et `ADMIN_PASSWORD`. N’exposez pas SQLite sur le Web comme base de production.

## Version en ligne — Vercel + Supabase

L’application est déployée sur Vercel (fonction PHP 8.5 `vercel-php`, interface statique en CDN) avec une base **PostgreSQL Supabase** : [https://appmenu-theta.vercel.app](https://appmenu-theta.vercel.app).

| Espace | URL |
|---|---|
| Menu tactile clients | https://appmenu-theta.vercel.app/ |
| Caisse | https://appmenu-theta.vercel.app/caisse |
| Administration | https://appmenu-theta.vercel.app/admin |

Le compte administrateur (`ADMIN_EMAIL`) et son mot de passe sont définis dans les variables d’environnement du projet Vercel ; ils ne sont pas versionnés. Les comptes caisse nominatifs se créent depuis **Administration → Équipe**.

Sur cette plateforme, il n’y a pas de disque persistant : les **sessions** et les **photos téléversées** sont stockées dans PostgreSQL (`sessions`, `product_images`), et le menu, les commandes et les comptes vivent dans le schéma `omega3` de Supabase. Le détail de la configuration est dans [`docs/deploiement.md`](docs/deploiement.md).

## Architecture et persistance

- PHP 8+, endpoints REST JSON dans `src/api.php`, avec sessions HTTPOnly/SameSite, contrôle de rôle, jeton CSRF, requêtes PDO préparées et validations côté serveur.
- Le moteur sélectionne **automatiquement SQLite en local** et prend en charge **MySQL/MariaDB** (`DATABASE_URL=mysql://…`) et **PostgreSQL/Supabase** (`DATABASE_URL=postgres://…?sslmode=require&schema=omega3`) en production. Créez auparavant la base, le rôle et le schéma avec les privilèges nécessaires. Avec PostgreSQL/MySQL, les sessions HTTP et les photos téléversées sont conservées en base, ce qui permet un hébergement sans disque persistant (Vercel).
- Tables relationnelles `users`, `categories`, `products`, `restaurant_tables`, `orders`, `order_items`, `settings`. Comptes de caisse nominatifs (création/désactivation/réinitialisation depuis le tableau de bord), rôle caisse distinct du rôle administrateur; les tablettes clients utilisent une interface publique sans identifiants. Clé d’idempotence unique + transaction SQL pour chaque commande ; le serveur recalcule chaque prix, vérifie les disponibilités et enregistre la photographie des noms et tarifs, même si le menu évolue ensuite.
- Menu public sans compte ; caisse et panneau d’administration authentifiés. Les commandes de table entrent en caisse au statut `En attente` en interrogeant l’API toutes les 3,5 secondes, sans WebSocket ou infrastructure payante. Les sessions avec cookie `SameSite=Strict` doivent fonctionner sur la même origine — ne servez pas caisse, admin et menu depuis des noms d’hôte distincts.
- Le ticket est imprimable par la boîte d’impression du navigateur. Déclenchement de notifications sonores après activation explicite dans la caisse.
- Le nom `FRITUR` est conservé tel que fourni. Les portions sont représentées comme trois articles distincts avec les prix fournis ; le menu demandé ne précise pas le détail des composants de chaque portion.

### Mise en production MySQL/MariaDB

Exemples de base MySQL, variables PHP-FPM, Nginx/TLS et contrôle avant service : [`docs/deploiement.md`](docs/deploiement.md).

1. Déployer sur un serveur PHP **8.1+** avec `pdo_mysql`, `mbstring` et `fileinfo` ; configurer HTTPS.
2. Créer une base MySQL/MariaDB en `utf8mb4`, puis provisionner un `.env` **hors du web-root**, à partir de `.env.example`. Définir `DATABASE_URL` et `APP_URL`, `APP_ENV=production`, `SESSION_SECURE=true`, `ADMIN_EMAIL`, un `ADMIN_PASSWORD` aléatoire d’au moins 16 caractères. Le backend refuse les nouvelles installations en environnement `production` si le mot de passe n’est pas défini ou trop court. **Ne publiez jamais `.env`.**
3. Exécuter le serveur/application sous un compte sans privilèges, attribuer à `storage/uploads/` uniquement l’accès en écriture à l’utilisateur PHP, et sauvegarder la base et les photos.
4. Au premier appel API, le schéma et les valeurs initiales du menu/table sont créés sans commande factice. L’application ne configure ni paiement en ligne, ni canaux WhatsApp/Email, ni authentification multifactorielle. Configurez les comptes de l’équipe dans **Administration → Équipe** avant l’ouverture au public.
5. Mettre un proxy TLS en frontal sur PHP-FPM ; router `/api/*`, `/caisse`, `/admin` et les routes publiques vers `public/index.php` (ou employer la réécriture Apache fournie dans `public/.htaccess`), et exposer les photos par le contrôleur ou un alias contrôlé du reverse proxy. La session sécurisée requiert HTTPS.
6. Tester `/api/health`, la connexion, le menu, un cycle client → caisse → `Validée` → `Payée`, l’impression, et l’import contrôlé des photos avant le service.

Le pont Node/PHP de développement (`server.mjs`) et le serveur PHP intégré servent à la démonstration ; **ils ne constituent pas des serveurs de production**. En production, servez PHP-FPM derrière un proxy TLS et activez la réécriture vers `public/index.php`. L’API expose un polling en temps réel rapproché (3,5 secondes) ; elle n’installe ni Redis/Reverb, ni Flutter : la tablette utilise une web app tactile installable et responsive sur navigateur. Le système de paiement reste une saisie et une confirmation de statut au comptoir, pas un traitement bancaire.

## Tests

Depuis la racine :

```sh
php tests/smoke.php
php tests/http-smoke.php
```

Les deux tests utilisent des bases SQLite temporaires. Le premier valide les 42 plats/prix/catégories/portions et les calculs. Le test HTTP vérifie connexion/autorisation, sélection de table, enregistrement à 160 DH, rejeu idempotent, validation caisse, paiement et historique. Aucune commande de test n’est ajoutée à la base persistante.
