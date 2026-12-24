# Guide de démarrage local & déploiement public — MARIAGE ACCESS

**Événement :** Mariage de Mr & Mrs Fall — 25 décembre 2026 — Dakar, Sénégal.

---

## 1. Lancement local (Windows PowerShell)

### Vérifier l'environnement
```powershell
cd C:\Users\USER\Desktop\MARIAGE_ACCESS
php -v
php -m | Select-String -Pattern 'pdo_mysql|gd|intl|mbstring|openssl'
```

> **Note :** si `gd` est activé, les QR codes sont générés en **PNG**. Sinon, Mariage Access bascule automatiquement en **SVG** sans erreur.

### Installer / vérifier la base de données MySQL
Votre fichier `.env.local` pointe déjà vers MySQL (`mariage_access`). Exécutez :
```powershell
php bin\console doctrine:database:create --if-not-exists
php bin\console doctrine:migrations:migrate --no-interaction
```

### Créer le premier compte administrateur
Aucun mot de passe n'est écrit en dur dans le code :
```powershell
php bin\console app:create-admin --nom="Administrateur Fall" --email="admin@mariagefall.sn"
```
(Le mot de passe vous sera demandé de façon masquée.)

### Charger les 327 invités officiels + générer leurs QR codes
```powershell
php bin\console app:seed-invites --admin-email="admin@mariagefall.sn"
```
*(La commande ignore automatiquement les invités déjà présents dans MySQL — sans risque de doublon si vous la relancez.)*

### Lancer les tests automatisés
```powershell
php bin\phpunit
```

### Démarrer le serveur local
Avec le serveur PHP intégré :
```powershell
php -S 127.0.0.1:8000 -t public
```
Ou avec Symfony CLI :
```powershell
symfony server:start
```
Ouvrez ensuite : **http://127.0.0.1:8000**

---

## 2. Préparer le déploiement public (gratuit / faible coût)

> **Avertissement important sur les hébergements gratuits :**
> Les offres gratuites ne garantissent ni une disponibilité permanente (SLA), ni l'absence de mise en veille (cold start de 15 à 60 s). Pour un événement réel comme le mariage du 25 décembre 2026 :
> - Réveillez l'application 15 minutes avant l'ouverture des portes.
> - Testez avec 2 à 3 smartphones différents en 4G la veille.
> - Gardez une exportation de la liste des invités en secours.
> - Si vous stockez les images QR dans `var/qrcodes/`, utilisez un **volume persistant** (ou un hébergement PHP classique type Alwaysdata).

### Option A — Alwaysdata (Recommandé pour Symfony + MySQL + HTTPS gratuit)
Alwaysdata propose un plan gratuit (100 Mo) avec PHP 8.x, MySQL, SSH et certificat SSL HTTPS gratuit.

1. Créez un compte sur Alwaysdata et créez une base **MySQL** dans *Bases de données → MySQL*.
2. Transférez le projet via Git ou SFTP (sans `.env.local` ni `var/`).
3. Dans *Sites → Configuration*, réglez :
   - Type : **PHP** (PHP 8.4/8.5 si disponible, sinon vérifiez `endroid/qr-code` version).
   - Répertoire racine : `/home/<compte>/MARIAGE_ACCESS/public`
   - HTTPS forcé : activé.
4. Définissez les variables d'environnement (voir `.env.prod.example`) :
   - `APP_ENV=prod`
   - `APP_DEBUG=0`
   - `APP_SECRET=<clé aléatoire 64 hex>`
   - `DEFAULT_URI=https://<votre-sous-domaine>.alwaysdata.net`
   - `APP_FORCE_HTTPS=1`
   - `TRUSTED_PROXIES=REMOTE_ADDR`
   - `DATABASE_URL="mysql://USER:PASS@mysql-<compte>.alwaysdata.net:3306/<nom_base>?serverVersion=8.0.32&charset=utf8mb4"`
5. En SSH sur le serveur :
   ```bash
   composer install --no-dev --optimize-autoloader
   php bin/console asset-map:compile --env=prod
   php bin/console cache:clear --env=prod
   php bin/console doctrine:migrations:migrate --no-interaction
   php bin/console app:create-admin
   ```

### Option B — Render / Railway (via le `Dockerfile` inclus)
Le projet inclut un [Dockerfile](Dockerfile) PHP 8.5 + Apache + `pdo_mysql` + `gd` + `opcache` prêt à l'emploi.

1. Poussez votre code sur un dépôt GitHub privé (vérifiez que `.env.local` n'est **pas** commité).
2. Créez un service **Web Service (Docker)** relié au dépôt.
3. Ajoutez une base MySQL distante (Railway MySQL, Aiven MySQL, TiDB Cloud ou PlanetScale/FreeSQLDatabase compatible MySQL 8/9).
4. Configurez les variables d'environnement listées dans `.env.prod.example` :
   - `APP_ENV=prod`
   - `APP_DEBUG=0`
   - `APP_SECRET=...` (généré avec `php -r "echo bin2hex(random_bytes(32)).PHP_EOL;"`)
   - `DEFAULT_URI=https://votre-app.onrender.com`
   - `APP_FORCE_HTTPS=1`
   - `TRUSTED_PROXIES=REMOTE_ADDR`
   - `DATABASE_URL="mysql://..."`
5. **Important :** attachez un volume persistant sur `/var/www/html/var/qrcodes` afin que les images QR ne soient pas perdues lors d'un redéploiement.
6. Une fois déployé, créez l'admin via le shell du service :
   ```bash
   php bin/console app:create-admin
   ```

---

## 3. Checklist de sécurité avant le jour J

- [ ] `APP_ENV=prod` et `APP_DEBUG=0` actifs en production.
- [ ] `APP_SECRET` unique et aléatoire (jamais vide ni partagé).
- [ ] HTTPS actif (obligatoire pour la caméra des smartphones iOS/Android).
- [ ] Un compte personnel distinct créé pour **chaque agent** de contrôle.
- [ ] Test réel effectué : 2 téléphones scannant le **même QR code simultanément** → un seul « Invitation valide », l'autre « Déjà utilisée ».
- [ ] Test d'une invitation révoquée → « Invitation révoquée — Entrée refusée ».
- [ ] Test d'un QR code inconnu → « QR code invalide — Entrée refusée ».
- [ ] Sauvegarde MySQL effectuée la veille du 25 décembre 2026 (`mysqldump`).

---

## 4. Résumé des routes principales

| Route | Rôle requis | Description |
| :--- | :--- | :--- |
| `/` | Public | Page d'accueil Mr & Mrs Fall |
| `/connexion` | Public | Authentification sécurisée CSRF |
| `/admin/dashboard` | `ROLE_ADMIN` | Tableau de bord et statistiques MySQL réelles |
| `/admin/invitations` | `ROLE_ADMIN` | Liste, recherche, filtres, pagination |
| `/admin/invitations/nouvelle` | `ROLE_ADMIN` | Création + génération automatique QR code |
| `/admin/invitations/{id}` | `ROLE_ADMIN` | Détail, révocation, réactivation, régénération QR |
| `/admin/invitations/{id}/qr/telecharger` | `ROLE_ADMIN` | Téléchargement sécurisé du QR code |
| `/admin/invitations/{id}/carte` | `ROLE_ADMIN` | Carte d'invitation PNG, impression & WhatsApp |
| `/admin/agents` | `ROLE_ADMIN` | Création et activation/désactivation des agents |
| `/admin/historique` | `ROLE_ADMIN` | Journal complet des scans filtrable |
| `/scanner` | `ROLE_AGENT` / `ROLE_ADMIN` | Scanner QR caméra mobile |
| `/scanner/verifier` | `ROLE_AGENT` / `ROLE_ADMIN` | API POST atomique (transaction SQL) |
| `/scanner/resultat/{id}` | `ROLE_AGENT` / `ROLE_ADMIN` | Fiche de résultat d'un scan |
