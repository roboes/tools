# Urlaubsverwaltung + Zeiterfassung + Keycloak

> [!NOTE]  
> Last update: 2026-12-15

---

## Architecture overview

```
Internet
    │  HTTPS
    ▼
Cloudflare
    ├── hr.website.com/urlaubsverwaltung → Cloudflare Access policy
    │   ├── Office IP(s) → pass through
    │   └── Other IPs    → Zero Trust login screen
    │
    │  HTTPS
    ▼
NGINX on Debian 13 (Virtualmin)  - hr.website.com
    ├── /realms/  /resources/  /js/    ──► 127.0.0.1:8090  Keycloak
    ├── /urlaubsverwaltung/*           ──► 127.0.0.1:8010  Urlaubsverwaltung (leave management)
    ├── /zeiterfassung/*               ──► 127.0.0.1:8011  Zeiterfassung (clock-in/out)
    └── /                              ──► redirect → /zeiterfassung/

Docker network: keycloak_default
    ├── keycloak:8080      IdP - shared by both apps
    ├── urlaubsverwaltung  Spring Boot - back-channel → keycloak:8080
    └── zeiterfassung      Spring Boot - back-channel → keycloak:8080

Keycloak Admin UI:
    SSH tunnel → localhost:8090 → /admin/  (not exposed publicly - Cloudflare blocks origin IP access)
```

---

## Variables

Run this block first in a fresh shell. All subsequent steps reference these variables - they must stay in scope.

```sh
# Settings
domain="website.com"
domain_root_path="/home/${domain}"
subdomain="hr"
system_user="website"
server_ip="100.00.000.01"

zeiterfassung_version="3.9.0"

keycloak_http_port=8090
keycloak_db_name="${system_user}_keycloak"
keycloak_db_user="${system_user}_keycloak_user"
keycloak_db_password=$(openssl rand -base64 32 | tr -dc 'A-Za-z0-9')
keycloak_realm="urlaubsverwaltung"
keycloak_user_group="${system_user}_hr"

zeiterfassung_http_port=8011
zeiterfassung_db_name="${system_user}_zeiterfassung"
zeiterfassung_db_user="${system_user}_zeiterfassung_user"
zeiterfassung_db_password=$(openssl rand -base64 32 | tr -dc 'A-Za-z0-9')

urlaubsverwaltung_http_port=8010
urlaubsverwaltung_db_name="${system_user}_urlaubsverwaltung"
urlaubsverwaltung_db_user="${system_user}_urlaubsverwaltung_user"
urlaubsverwaltung_db_password=$(openssl rand -base64 32 | tr -dc 'A-Za-z0-9')

oidc_secret=$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9')

# Keycloak bootstrap admin (master realm only - not used to log into the apps)
keycloak_admin_user="admin"
keycloak_admin_password=$(openssl rand -base64 16 | tr -dc 'A-Za-z0-9')

# First app user - will automatically get the Office (admin) role in Urlaubsverwaltung because the Urlaubsverwaltung database is empty on first login
first_user_email="email@website.com"
first_user_firstname="Firstname"
first_user_lastname="Lastname"
first_user_password=$(openssl rand -base64 12 | tr -dc 'A-Za-z0-9')

# Mail server
mail_host="smtp.gmail.com"
mail_port=587
mail_username="email@website.com"
mail_password="yoursmtppassword"
mail_from="email@website.com"
mail_from_name="Website HR Portal"

# Sync bot
sync_client_id="${system_user}-hr-sync-bot"
sync_bot_username="${system_user}-hr-sync-bot"
sync_client_secret=$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9')
sync_bot_password=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9')
```

```sh
# Echo all settings for verification
echo "---"
echo "domain:                        ${domain}"
echo "domain_root_path:              ${domain_root_path}"
echo "subdomain:                     ${subdomain}"
echo "system_user:                   ${system_user}"
echo "---"
echo "zeiterfassung_version:         ${zeiterfassung_version}"
echo "---"
echo "keycloak_http_port:            ${keycloak_http_port}"
echo "keycloak_db_name:              ${keycloak_db_name}"
echo "keycloak_db_user:              ${keycloak_db_user}"
echo "keycloak_db_password:          ${keycloak_db_password}"
echo "keycloak_user_group:           ${keycloak_user_group}"
echo "keycloak_admin_user:           ${keycloak_admin_user}"
echo "keycloak_admin_password:       ${keycloak_admin_password}"
echo "---"
echo "zeiterfassung_http_port:       ${zeiterfassung_http_port}"
echo "zeiterfassung_db_name:         ${zeiterfassung_db_name}"
echo "zeiterfassung_db_user:         ${zeiterfassung_db_user}"
echo "zeiterfassung_db_password:     ${zeiterfassung_db_password}"
echo "---"
echo "urlaubsverwaltung_http_port:   ${urlaubsverwaltung_http_port}"
echo "urlaubsverwaltung_db_name:     ${urlaubsverwaltung_db_name}"
echo "urlaubsverwaltung_db_user:     ${urlaubsverwaltung_db_user}"
echo "urlaubsverwaltung_db_password: ${urlaubsverwaltung_db_password}"
echo "---"
echo "oidc_secret:                   ${oidc_secret}"
echo "---"
echo "first_user_email:              ${first_user_email}"
echo "first_user_firstname:          ${first_user_firstname}"
echo "first_user_lastname:           ${first_user_lastname}"
echo "first_user_password:           ${first_user_password}"
echo "---"
echo "mail_host:                     ${mail_host}"
echo "mail_port:                     ${mail_port}"
echo "mail_username:                 ${mail_username}"
echo "mail_password:                 ${mail_password}"
echo "mail_from:                     ${mail_from}"
echo "mail_from_name:                ${mail_from_name}"
echo "---"
echo "sync_client_id:                ${sync_client_id}"
echo "sync_client_secret:            ${sync_client_secret}"
echo "sync_bot_username:             ${sync_bot_username}"
echo "sync_bot_password:             ${sync_bot_password}"
echo "---"
```

---

## Subdomain & Directory

```sh
# Create the hr.website.com subdomain in Virtualmin
virtualmin create-domain \
  --domain ${subdomain}.${domain} \
  --parent ${domain} \
  --dir \
  --logrotate \
  --virtualmin-nginx \
  --virtualmin-awstats

# Create the shared app directory under the subdomain
mkdir -p ${domain_root_path}/domains/${subdomain}.${domain}/hr
chown -R ${system_user}:${system_user} ${domain_root_path}/domains/${subdomain}.${domain}/hr

# Allow the system user to run Docker commands
usermod -aG docker ${system_user}
```

---

## Keycloak

### Realm import JSON

Keycloak imports this file on first start, creating the realm, both OIDC clients, the HR group, and all Zeiterfassung roles in one shot.

```sh
# Create the import directory
mkdir -p "${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/import"

# Write the realm JSON - shell expands ${variables} from the Variables block above
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/import/${keycloak_realm}-realm.json"
{
  "realm": "${keycloak_realm}",
  "enabled": true,
  "displayName": "${mail_from_name}",
  "loginTheme": "${system_user}",
  "sslRequired": "external",
  "registrationAllowed": false,
  "loginWithEmailAllowed": true,
  "duplicateEmailsAllowed": false,
  "resetPasswordAllowed": true,
  "registrationEmailAsUsername": true,
  "editUsernameAllowed": false,
  "bruteForceProtected": true,
  "accessTokenLifespan": 300,
  "ssoSessionIdleTimeout": 2592000,
  "ssoSessionMaxLifespan": 2592000,
  "rememberMe": true,
  "clients": [
    {
      "clientId": "urlaubsverwaltung",
      "name": "Urlaubsverwaltung",
      "enabled": true,
      "clientAuthenticatorType": "client-secret",
      "secret": "${oidc_secret}",
      "standardFlowEnabled": true,
      "directAccessGrantsEnabled": false,
      "redirectUris": ["https://${subdomain}.${domain}/urlaubsverwaltung/login/oauth2/code/default"],
      "webOrigins": ["https://${subdomain}.${domain}"],
      "protocol": "openid-connect",
      "publicClient": false,
      "fullScopeAllowed": true,
      "defaultClientScopes": ["web-origins","acr","profile","roles","email"],
      "optionalClientScopes": ["address","phone","offline_access","microprofile-jwt"],
      "attributes": {
        "post.logout.redirect.uris": "https://${subdomain}.${domain}/urlaubsverwaltung/*"
      }
    },
    {
      "clientId": "zeiterfassung",
      "name": "Zeiterfassung",
      "enabled": true,
      "clientAuthenticatorType": "client-secret",
      "secret": "${oidc_secret}",
      "standardFlowEnabled": true,
      "directAccessGrantsEnabled": false,
      "redirectUris": ["https://${subdomain}.${domain}/zeiterfassung/login/oauth2/code/default"],
      "webOrigins": ["https://${subdomain}.${domain}"],
      "protocol": "openid-connect",
      "publicClient": false,
      "fullScopeAllowed": true,
      "defaultClientScopes": ["web-origins","acr","profile","roles","email"],
      "optionalClientScopes": ["address","phone","offline_access","microprofile-jwt"],
      "attributes": {
        "post.logout.redirect.uris": "https://${subdomain}.${domain}/zeiterfassung/*"
      }
    }
  ],
  "roles": {
    "realm": [
      {"name": "USER",                                    "description": "Urlaubsverwaltung: basic access, request own leave"},
      {"name": "DEPARTMENT_HEAD",                         "description": "Urlaubsverwaltung: approve leave for own department"},
      {"name": "SECOND_STAGE_AUTHORITY",                  "description": "Urlaubsverwaltung: second-stage approver in two-level workflows"},
      {"name": "BOSS",                                    "description": "Urlaubsverwaltung: approve leave for all employees across departments"},
      {"name": "OFFICE",                                  "description": "Urlaubsverwaltung: HR admin - manage settings, receive all notifications"},
      {"name": "INACTIVE",                                "description": "Urlaubsverwaltung: deactivated user, no access"},
      {"name": "APPLICATION_ADD",                         "description": "Urlaubsverwaltung: submit leave applications"},
      {"name": "APPLICATION_EDIT",                        "description": "Urlaubsverwaltung: edit leave applications"},
      {"name": "APPLICATION_CANCEL",                      "description": "Urlaubsverwaltung: cancel leave applications"},
      {"name": "APPLICATION_CANCELLATION_REQUESTED",      "description": "Urlaubsverwaltung: handle cancellation requests"},
      {"name": "PERSON_ADD",                              "description": "Urlaubsverwaltung: add new persons/employees"},
      {"name": "SICK_NOTE_VIEW",                          "description": "Urlaubsverwaltung: view sick notes"},
      {"name": "SICK_NOTE_ADD",                           "description": "Urlaubsverwaltung: add sick notes"},
      {"name": "SICK_NOTE_EDIT",                          "description": "Urlaubsverwaltung: edit sick notes"},
      {"name": "SICK_NOTE_CANCEL",                        "description": "Urlaubsverwaltung: cancel sick notes"},
      {"name": "SICK_NOTE_COMMENT",                       "description": "Urlaubsverwaltung: comment on sick notes"},
      {"name": "ZEITERFASSUNG_USER",                      "description": "Zeiterfassung: basic access to record own working hours"},
      {"name": "ZEITERFASSUNG_VIEW_REPORT_ALL",           "description": "Zeiterfassung: view reports for all team members"},
      {"name": "ZEITERFASSUNG_WORKING_TIME_EDIT_ALL",     "description": "Zeiterfassung: edit working time settings for all users"},
      {"name": "ZEITERFASSUNG_TIME_ENTRY_EDIT_ALL",       "description": "Zeiterfassung: create/update/delete time entries for others"},
      {"name": "ZEITERFASSUNG_OVERTIME_ACCOUNT_EDIT_ALL", "description": "Zeiterfassung: edit overtime accounts for all users"},
      {"name": "ZEITERFASSUNG_PERMISSIONS_EDIT_ALL",      "description": "Zeiterfassung: manage application permissions for all users"},
      {"name": "ZEITERFASSUNG_SETTINGS_GLOBAL",           "description": "Zeiterfassung: configure global application settings"}
    ]
  },
  "smtpServer": {
    "host": "${mail_host}",
    "port": "${mail_port}",
    "from": "${mail_from}",
    "fromDisplayName": "${mail_from_name}",
    "starttls": "true",
    "auth": "true",
    "user": "${mail_username}",
    "password": "${mail_password}"
  },
  "groups": [
    {
      "name": "${keycloak_user_group}",
      "realmRoles": [
        "USER",
        "DEPARTMENT_HEAD",
        "SECOND_STAGE_AUTHORITY",
        "BOSS",
        "OFFICE",
        "APPLICATION_ADD",
        "APPLICATION_EDIT",
        "APPLICATION_CANCEL",
        "APPLICATION_CANCELLATION_REQUESTED",
        "PERSON_ADD",
        "SICK_NOTE_VIEW",
        "SICK_NOTE_ADD",
        "SICK_NOTE_EDIT",
        "SICK_NOTE_CANCEL",
        "SICK_NOTE_COMMENT",
        "ZEITERFASSUNG_USER",
        "ZEITERFASSUNG_VIEW_REPORT_ALL",
        "ZEITERFASSUNG_WORKING_TIME_EDIT_ALL",
        "ZEITERFASSUNG_TIME_ENTRY_EDIT_ALL",
        "ZEITERFASSUNG_OVERTIME_ACCOUNT_EDIT_ALL",
        "ZEITERFASSUNG_PERMISSIONS_EDIT_ALL",
        "ZEITERFASSUNG_SETTINGS_GLOBAL"
      ]
    }
  ]
}

EOF
```

### Theme

```sh
# Create theme directory structure
mkdir -p "${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/themes/${system_user}/login/resources/css"

# theme.properties - extend built-in Keycloak login theme
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/themes/${system_user}/login/theme.properties"
parent=keycloak
import=common/keycloak
styles=css/login.css
EOF

# login.css
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/themes/${system_user}/login/resources/css/login.css"
:root {
    --color-cararra: #ECEAE3;
    --color-dove-gray-light: rgba(101, 101, 101, 0.1);
    --color-mine-shaft: #262626;
    --color-mongoose: #BCA38A;
    --color-pampas: #F2F0EB;
    --color-sandal: #AB8C6C;
    --color-coffee-dark: #5c4033;
    --color-white: #FFFFFF;
}

/* Page background */
html, body, .login-pf, .login-pf body {
    background: var(--color-pampas) !important;
    background-image: none !important;
    min-height: 100vh;
}

/* Align contents toward top */
.login-pf-page {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-start !important;
    min-height: 100vh;
    padding-top: 80px !important;
    padding-bottom: 40px;
}

/* Logo container & HR Portal subtitle */
#kc-header {
    margin-bottom: 24px;
    width: 100%;
    max-width: 320px;
    text-align: center;
}

#kc-header-wrapper {
    font-size: 0 !important;
    color: transparent !important;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
}

#kc-header-wrapper::before {
    content: '';
    display: block;
    width: 220px;
    height: 70px;
    background: url('https://${domain}/wp-content/uploads/${system_user}-logo.svg') no-repeat center / contain;
    filter: invert(28%) sepia(21%) saturate(982%) hue-rotate(346deg) brightness(92%) contrast(88%);
}

#kc-header-wrapper::after {
    content: 'HR Portal';
    display: block;
    font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
    font-size: 18px;
    font-weight: 700;
    color: var(--color-coffee-dark);
    letter-spacing: 0.08em;
    margin-top: 10px;
}

/* Hide default page title */
#kc-page-title {
    display: none !important;
}

/* Unified Card Container */
#kc-container-wrapper,
#kc-form-login-wrapper,
#kc-container {
    width: 100% !important;
    max-width: 320px !important;
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
    padding: 0 !important;
    margin: 0 auto !important;
}

.card-pf,
.login-pf-page .card-pf {
    background: var(--color-cararra) !important;
    border: 1px solid var(--color-dove-gray-light) !important;
    border-radius: 10px !important;
    box-shadow: none !important;
    padding: 24px !important;
    width: 100% !important;
    max-width: 320px !important;
    margin: 0 auto !important;
}

/* Labels */
label,
.pf-c-form__label,
.pf-v5-c-form__label,
#kc-form-wrapper label {
    color: var(--color-mine-shaft) !important;
    font-size: 14px !important;
    font-weight: 400 !important;
    margin-bottom: 6px !important;
    display: block;
}

/* Remove outer styling from patternfly input groups (prevents double background box) */
.pf-c-input-group,
.pf-c-input-group__item,
.pf-v5-c-input-group,
.pf-v5-c-input-group__item {
    background: transparent !important;
    background-color: transparent !important;
    border: none !important;
    box-shadow: none !important;
    padding: 0 !important;
    margin: 0 !important;
    width: 100% !important;
}

/* Apply background styling directly to actual input elements */
input.pf-c-form-control,
input.pf-v5-c-form-control,
input[type="text"],
input[type="password"],
input[type="email"] {
    background-color: var(--color-dove-gray-light) !important;
    background: var(--color-dove-gray-light) !important;
    color: var(--color-mine-shaft) !important;
    border: 1px solid var(--color-dove-gray-light) !important;
    border-radius: 3px !important;
    height: 40px !important;
    padding: 0 10px !important;
    font-size: 14px !important;
    box-shadow: none !important;
    width: 100% !important;
}

input:focus,
.pf-c-form-control:focus,
.pf-v5-c-form-control:focus {
    border-color: var(--color-sandal) !important;
    outline: none !important;
}

/* Hide Password Toggle Icon (Eye Button) */
.pf-c-button.pf-m-control,
.pf-v5-c-button.pf-m-control,
button[aria-label*="password"],
button[aria-label*="Password"],
.pf-c-form-control + button,
.pf-v5-c-form-control + button,
#kc-input-wrapper button,
.login-pf-settings + button,
i.fa-eye,
i.fa-eye-slash {
    display: none !important;
}

/* Remember Me Checkbox */
.login-pf-settings {
    margin-top: 16px !important;
    margin-bottom: 16px !important;
    display: flex;
    align-items: center;
}

.login-pf-settings label {
    font-size: 13px !important;
    font-weight: normal !important;
    margin-bottom: 0 !important;
}

/* Submit Button */
.pf-c-button[type="submit"],
.pf-v5-c-button[type="submit"],
#kc-login {
    background-color: var(--color-mine-shaft) !important;
    border: 2px solid var(--color-mine-shaft) !important;
    border-radius: 0 !important;
    color: var(--color-white) !important;
    font-size: 14px !important;
    font-weight: 500 !important;
    padding: 10px 20px !important;
    height: auto !important;
    width: auto !important;
    min-width: 90px;
    float: right;
    cursor: pointer;
    transition: all 0.3s !important;
    margin-top: 10px !important;
}

.pf-c-button[type="submit"]:hover,
.pf-v5-c-button[type="submit"]:hover,
#kc-login:hover {
    background-color: #000000 !important;
    border-color: #000000 !important;
}

/* Bottom Links */
#kc-form-options a,
#kc-registration a,
.login-pf-page a {
    color: var(--color-sandal) !important;
    font-size: 13px !important;
    text-decoration: none !important;
}

#kc-form-options a:hover,
#kc-registration a:hover,
.login-pf-page a:hover {
    color: var(--color-mongoose) !important;
}

EOF
```

### Docker Compose

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/docker-compose.keycloak.yml"
name: keycloak
services:

  keycloak_db:
    container_name: "keycloak_postgres_${system_user}"
    image: postgres:18
    command: postgres -c shared_buffers=16MB -c max_connections=30
    restart: unless-stopped
    environment:
      - POSTGRES_DB=\${KEYCLOAK_DB_NAME}
      - POSTGRES_USER=\${KEYCLOAK_DB_USER}
      - POSTGRES_PASSWORD=\${KEYCLOAK_DB_PASSWORD}
    volumes:
      - \${KEYCLOAK_DB_DATA_LOCATION}:/var/lib/postgresql
    healthcheck:
      test: ["CMD", "pg_isready", "-U", "\${KEYCLOAK_DB_USER}"]
      interval: 10s
      timeout: 5s
      retries: 5
      start_period: 20s

  keycloak:
    container_name: "keycloak_server_${system_user}"
    image: quay.io/keycloak/keycloak:latest
    # start-dev: TLS is terminated by NGINX, so Keycloak runs plain HTTP internally.
    # --import-realm: auto-imports the realm JSON on first boot.
    command: ["start-dev", "--import-realm"]
    restart: unless-stopped
    depends_on:
      keycloak_db:
        condition: service_healthy
    ports:
      - "127.0.0.1:\${KEYCLOAK_HTTP_PORT}:8080"
    networks:
      default:
        aliases:
          - keycloak    # other containers reach Keycloak at http://keycloak:8080
    environment:
      - JAVA_OPTS_APPEND=-Xms128m -Xmx384m
      # Bootstrap admin - only active on first start; used to access /admin/ via SSH tunnel
      - KC_BOOTSTRAP_ADMIN_USERNAME=\${KEYCLOAK_ADMIN_USER}
      - KC_BOOTSTRAP_ADMIN_PASSWORD=\${KEYCLOAK_ADMIN_PASSWORD}

      # PostgreSQL database for Keycloak's own data
      - KC_DB=postgres
      - KC_DB_URL=jdbc:postgresql://keycloak_db:5432/\${KEYCLOAK_DB_NAME}
      - KC_DB_USERNAME=\${KEYCLOAK_DB_USER}
      - KC_DB_PASSWORD=\${KEYCLOAK_DB_PASSWORD}

      # Tell Keycloak it's behind a reverse proxy that sends X-Forwarded-* headers
      - KC_PROXY_HEADERS=xforwarded
      - KC_HTTP_ENABLED=true

      # Public URL - Keycloak uses this to build redirect URIs and the issuer claim in JWTs
      - KC_HOSTNAME=https://\${KEYCLOAK_DOMAIN}

      # Single-node setup - no Infinispan cluster needed
      - KC_CACHE=local
    volumes:
      - \${KEYCLOAK_IMPORT_LOCATION}:/opt/keycloak/data/import
      - \${KEYCLOAK_THEMES_LOCATION}:/opt/keycloak/themes

networks:
  default:
    name: keycloak_default

EOF
```

### Environment File

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.keycloak"
KEYCLOAK_HTTP_PORT=${keycloak_http_port}
KEYCLOAK_DOMAIN=${subdomain}.${domain}

KEYCLOAK_ADMIN_USER=${keycloak_admin_user}
KEYCLOAK_ADMIN_PASSWORD=${keycloak_admin_password}

KEYCLOAK_DB_NAME=${keycloak_db_name}
KEYCLOAK_DB_USER=${keycloak_db_user}
KEYCLOAK_DB_PASSWORD=${keycloak_db_password}

KEYCLOAK_DB_DATA_LOCATION=${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/postgres
KEYCLOAK_IMPORT_LOCATION=${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/import
KEYCLOAK_THEMES_LOCATION=${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/themes

EOF

chmod 600 "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.keycloak"
```

### Start & Verify

```sh
# Create data directories
mkdir -p "${domain_root_path}/domains/${subdomain}.${domain}/hr/keycloak/"{postgres,import,themes}

cd ${domain_root_path}/domains/${subdomain}.${domain}/hr
docker compose -f docker-compose.keycloak.yml --env-file .env.keycloak up -d --pull always

# Watch for successful startup
docker logs keycloak_server_${system_user} -f | grep -i "started\|error"
```

### Create User

```sh
# Get a Keycloak admin token (uses the master realm bootstrap admin)
KEYCLOAK_TOKEN=$(curl -s \
  -d "client_id=admin-cli&grant_type=password" \
  -d "username=${keycloak_admin_user}&password=${keycloak_admin_password}" \
  http://localhost:${keycloak_http_port}/realms/master/protocol/openid-connect/token \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['access_token'])")

# Create the first HR admin user, assigned to the HR group in one call
curl -s -o /dev/null -w "HTTP %{http_code}\n" \
  -H "Authorization: Bearer ${KEYCLOAK_TOKEN}" \
  -H "Content-Type: application/json" \
  http://localhost:${keycloak_http_port}/admin/realms/urlaubsverwaltung/users \
  -d "{
    \"username\":      \"${first_user_email}\",
    \"email\":         \"${first_user_email}\",
    \"firstName\":     \"${first_user_firstname}\",
    \"lastName\":      \"${first_user_lastname}\",
    \"enabled\":       true,
    \"emailVerified\": true,
    \"groups\":        [\"${keycloak_user_group}\"],
    \"credentials\":   [{\"type\":\"password\",\"value\":\"${first_user_password}\",\"temporary\":true}]
  }"

echo "==> User created: ${first_user_email}"
echo "==> Temp password: ${first_user_password}"
echo "==> Group: ${keycloak_user_group}"
```

---

## Zeiterfassung

### ARM64 Native Build

> [!NOTE]  
> Re-run the build whenever you upgrade `zeiterfassung_version`.

```sh
# Clone source code
rm -rf /tmp/zeiterfassung-build
# git clone --depth=1 --branch zeiterfassung-${zeiterfassung_version} https://github.com/urlaubsverwaltung/zeiterfassung.git /tmp/zeiterfassung-build
git clone --branch zeiterfassung-${zeiterfassung_version} https://github.com/urlaubsverwaltung/zeiterfassung.git /tmp/zeiterfassung-build
cd /tmp/zeiterfassung-build

set -e

git config user.name "BuildBot"
git config user.email "build@local"
export GIT_EDITOR=true

# Fetch PR branches
git fetch origin pull/2184/head:pr-2184
git fetch origin pull/2335/head:pr-2335

# Create working build branch directly from current main
git checkout -B my-build origin/main

# Merge PR 2335 (taking PR 2335's new features on conflict)
git merge --no-edit pr-2335 || {
  echo "Merge conflict detected during PR 2335 merge, taking PR 2335 template additions..."
  git checkout --theirs src/main/resources/templates/reports/user-report-month.html
  git checkout --theirs src/main/resources/templates/reports/user-report-week.html
  git add src/main/resources/templates/reports/
  git commit --no-edit
}

# Merge PR 2184
git merge --no-edit pr-2184

# --- Restore ALL PR #2217 context-path wrappers (CSV + Navigation URLs) ---
REPORT_TEMPLATES=(
  "src/main/resources/templates/reports/user-report-month.html"
  "src/main/resources/templates/reports/user-report-week.html"
)

for template in "${REPORT_TEMPLATES[@]}"; do
  if [ -f "$template" ]; then
    sed -i \
      -e 's|th:href="${userReportPreviousSectionUrl}"|th:href="@{__${userReportPreviousSectionUrl}__}"|g' \
      -e 's|th:href="${userReportTodaySectionUrl}"|th:href="@{__${userReportTodaySectionUrl}__}"|g' \
      -e 's|th:href="${userReportNextSectionUrl}"|th:href="@{__${userReportNextSectionUrl}__}"|g' \
      -e 's|th:href="${userReportCsvDownloadUrlDetailed}"|th:href="@{__${userReportCsvDownloadUrlDetailed}__}"|g' \
      -e 's|th:href="${userReportCsvDownloadUrlAggregated}"|th:href="@{__${userReportCsvDownloadUrlAggregated}__}"|g' \
      "$template"
  fi
done

# Audit _user-select.html without making speculative changes
USER_SELECT_TEMPLATE="src/main/resources/templates/reports/_user-select.html"
if [ -f "$USER_SELECT_TEMPLATE" ]; then
  echo "=== _user-select.html URL bindings ==="
  grep -nE 'th:(href|action)=' "$USER_SELECT_TEMPLATE" || true
fi

# Stage and commit template repairs if modified
git add "${REPORT_TEMPLATES[@]}"

if ! git diff --cached --quiet; then
  git commit -m "Restore PR 2217 context-path wrappers on PR 2335 templates"
fi

# Explicitly verify that ALL required context-path wrappers are present
for template in "${REPORT_TEMPLATES[@]}"; do
  grep -q 'th:href="@{__${userReportPreviousSectionUrl}__}"' "$template" \
    || { echo "ERROR: PreviousSectionUrl context-path wrapper missing in $template"; exit 1; }
  grep -q 'th:href="@{__${userReportTodaySectionUrl}__}"' "$template" \
    || { echo "ERROR: TodaySectionUrl context-path wrapper missing in $template"; exit 1; }
  grep -q 'th:href="@{__${userReportNextSectionUrl}__}"' "$template" \
    || { echo "ERROR: NextSectionUrl context-path wrapper missing in $template"; exit 1; }
  grep -q 'th:href="@{__${userReportCsvDownloadUrlDetailed}__}"' "$template" \
    || { echo "ERROR: CsvDownloadUrlDetailed context-path wrapper missing in $template"; exit 1; }
  grep -q 'th:href="@{__${userReportCsvDownloadUrlAggregated}__}"' "$template" \
    || { echo "ERROR: CsvDownloadUrlAggregated context-path wrapper missing in $template"; exit 1; }
done

echo "SUCCESS: All PR 2217 navigation and CSV context-path wrappers are present."

# --- Log resulting report-template diff ---
echo "=== Report template diff relative to origin/main ==="
git diff origin/main...HEAD -- src/main/resources/templates/reports/


# Create multi-stage Dockerfile
cat > Dockerfile << 'DOCKERFILE'
# Build JAR inside container (no host Java/Maven needed)
FROM maven:3-eclipse-temurin-25 AS builder

# Node (downloaded by frontend-maven-plugin) needs libatomic
RUN apt-get update \
 && apt-get install -y --no-install-recommends libatomic1 \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . .
RUN chmod +x ./mvnw
RUN ./mvnw -q -DskipTests package

# Runtime
FROM eclipse-temurin:25-jre
WORKDIR /app
COPY --from=builder /app/target/zeiterfassung-*.jar app.jar
EXPOSE 8080
ENTRYPOINT ["java", "-jar", "app.jar"]
DOCKERFILE

# Build native ARM64 image
docker build --no-cache -t urlaubsverwaltung/zeiterfassung:${zeiterfassung_version}-arm64 .

# Clean up source directory
cd / && rm -rf /tmp/zeiterfassung-build
```

### Docker Compose

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/docker-compose.zeiterfassung.yml"
name: zeiterfassung
services:

  zeiterfassung_db:
    container_name: "zeiterfassung_postgres_${system_user}"
    image: postgres:18
    command: postgres -c shared_buffers=16MB -c max_connections=30
    restart: unless-stopped
    ports:
      - "127.0.0.1:5433:5432"
    environment:
      - POSTGRES_DB=\${ZEITERFASSUNG_DB_NAME}
      - POSTGRES_USER=\${ZEITERFASSUNG_DB_USER}
      - POSTGRES_PASSWORD=\${ZEITERFASSUNG_DB_PASSWORD}
    volumes:
      - \${ZEITERFASSUNG_DB_DATA_LOCATION}:/var/lib/postgresql
    healthcheck:
      test: ["CMD", "pg_isready", "-U", "\${ZEITERFASSUNG_DB_USER}"]
      interval: 10s
      timeout: 5s
      retries: 5
      start_period: 20s

  zeiterfassung:
    container_name: "zeiterfassung_${system_user}"
    image: urlaubsverwaltung/zeiterfassung:\${ZEITERFASSUNG_VERSION}-arm64
    restart: unless-stopped
    depends_on:
      zeiterfassung_db:
        condition: service_healthy
    ports:
      - "127.0.0.1:\${ZEITERFASSUNG_HTTP_PORT}:8080"
    extra_hosts:
      - "\${ZEITERFASSUNG_DOMAIN}=${server_ip}"
    networks:
      - default
      - keycloak_default
    environment:
      - JAVA_TOOL_OPTIONS=-Xms64m -Xmx256m
      - SERVER_FORWARD_HEADERS_STRATEGY=native
      - SERVER_SERVLET_CONTEXT_PATH=/zeiterfassung # Zeiterfassung is served under /zeiterfassung/ so it must generate correct links

      # PostgreSQL
      - SPRING_DATASOURCE_URL=jdbc:postgresql://zeiterfassung_db:5432/\${ZEITERFASSUNG_DB_NAME}
      - SPRING_DATASOURCE_USERNAME=\${ZEITERFASSUNG_DB_USER}
      - SPRING_DATASOURCE_PASSWORD=\${ZEITERFASSUNG_DB_PASSWORD}

      # OIDC - same pattern as Urlaubsverwaltung: public issuer, internal back-channel
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_ID=\${OIDC_CLIENT_ID}
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_SECRET=\${OIDC_CLIENT_SECRET}
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_NAME=Keycloak
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_SCOPE=openid,profile,email
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_AUTHORIZATION_GRANT_TYPE=authorization_code
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_REDIRECT_URI=https://\${ZEITERFASSUNG_DOMAIN}/zeiterfassung/login/oauth2/code/default
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_PROVIDER=default
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_AUTHENTICATION_METHOD=client_secret_basic

      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_AUTHORIZATION_URI=https://\${ZEITERFASSUNG_DOMAIN}/realms/urlaubsverwaltung/protocol/openid-connect/auth
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_ISSUER_URI=https://\${ZEITERFASSUNG_DOMAIN}/realms/urlaubsverwaltung
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_TOKEN_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/token
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_JWK_SET_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/certs
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_USER_INFO_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/userinfo
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_USER_NAME_ATTRIBUTE=preferred_username

      - SPRING_SECURITY_OAUTH2_RESOURCESERVER_JWT_ISSUER_URI=https://\${ZEITERFASSUNG_DOMAIN}/realms/urlaubsverwaltung
      - SPRING_SECURITY_OAUTH2_RESOURCESERVER_JWT_JWK_SET_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/certs

      - ZEITERFASSUNG_SECURITY_OIDC_LOGIN_FORM_URL=/oauth2/authorization/default
      - ZEITERFASSUNG_SECURITY_OIDC_CLAIM_MAPPERS_GROUP_CLAIM_ENABLED=false
      - ZEITERFASSUNG_SECURITY_OIDC_CLAIM_MAPPERS_REALM_ROLE_CLAIM_ENABLED=true
      - ZEITERFASSUNG_SECURITY_OIDC_SERVER_URL=https://\${ZEITERFASSUNG_DOMAIN}/realms/urlaubsverwaltung

      # Mail
      - SPRING_MAIL_HOST=\${MAIL_HOST}
      - SPRING_MAIL_PORT=\${MAIL_PORT}
      - SPRING_MAIL_USERNAME=\${MAIL_USERNAME}
      - SPRING_MAIL_PASSWORD=\${MAIL_PASSWORD}
      - SPRING_MAIL_PROPERTIES_MAIL_SMTP_AUTH=true
      - SPRING_MAIL_PROPERTIES_MAIL_SMTP_STARTTLS_ENABLE=true

      # Launchpad
      - SPRING_APPLICATION_JSON={"launchpad":{"name-default-locale":"de","apps":[{"url":"https://${subdomain}.${domain}/urlaubsverwaltung/","name":{"de":"Urlaubsverwaltung","en":"Leave Management"},"icon":"data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCI+PHJlY3QgeD0iMyIgeT0iNCIgd2lkdGg9IjE4IiBoZWlnaHQ9IjE4IiByeD0iMiIgZmlsbD0ibm9uZSIgc3Ryb2tlPSIjNDI5MmY0IiBzdHJva2Utd2lkdGg9IjIiLz48bGluZSB4MT0iMyIgeTE9IjkiIHgyPSIyMSIgeTI9IjkiIHN0cm9rZT0iIzQyOTJmNCIgc3Ryb2tlLXdpZHRoPSIyIi8+PGxpbmUgeDE9IjgiIHkxPSI0IiB4Mj0iOCIgeTI9IjIiIHN0cm9rZT0iIzQyOTJmNCIgc3Ryb2tlLXdpZHRoPSIyIi8+PGxpbmUgeDE9IjE2IiB5MT0iNCIgeDI9IjE2IiB5Mj0iMiIgc3Ryb2tlPSIjNDI5MmY0IiBzdHJva2Utd2lkdGg9IjIiLz48L3N2Zz4="}]}}

      # SpringDoc
      - SPRINGDOC_API_DOCS_ENABLED=false
      - SPRINGDOC_SWAGGER_UI_ENABLED=false

      # Logging
      - LOGGING_LEVEL_ORG_SPRINGFRAMEWORK_SECURITY=WARN

networks:
  default:
  keycloak_default:
    external: true

EOF
```

### Environment File

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.zeiterfassung"
ZEITERFASSUNG_VERSION=${zeiterfassung_version}
ZEITERFASSUNG_HTTP_PORT=${zeiterfassung_http_port}
ZEITERFASSUNG_DOMAIN=${subdomain}.${domain}

ZEITERFASSUNG_DB_NAME=${zeiterfassung_db_name}
ZEITERFASSUNG_DB_USER=${zeiterfassung_db_user}
ZEITERFASSUNG_DB_PASSWORD=${zeiterfassung_db_password}

OIDC_CLIENT_ID=zeiterfassung
OIDC_CLIENT_SECRET=${oidc_secret}

MAIL_HOST=${mail_host}
MAIL_PORT=${mail_port}
MAIL_USERNAME=${mail_username}
MAIL_PASSWORD=${mail_password}
MAIL_FROM=${mail_from}
MAIL_FROM_NAME="${mail_from_name}"

ZEITERFASSUNG_DB_DATA_LOCATION=${domain_root_path}/domains/${subdomain}.${domain}/hr/zeiterfassung/postgres

EOF

chmod 600 "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.zeiterfassung"
```

### Start

```sh
mkdir -p "${domain_root_path}/domains/${subdomain}.${domain}/hr/zeiterfassung/postgres"

cd ${domain_root_path}/domains/${subdomain}.${domain}/hr
docker compose -f docker-compose.zeiterfassung.yml --env-file .env.zeiterfassung up -d --force-recreate

docker logs zeiterfassung_${system_user} -f | grep -i "started\|error\|oauth"
```

---

## Urlaubsverwaltung

### Docker Compose

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/docker-compose.urlaubsverwaltung.yml"
name: urlaubsverwaltung
services:

  urlaubsverwaltung_db:
    container_name: "urlaubsverwaltung_postgres_${system_user}"
    image: postgres:18
    command: postgres -c shared_buffers=16MB -c max_connections=30
    restart: unless-stopped
    ports:
      - "127.0.0.1:5434:5432"
    environment:
      - POSTGRES_DB=\${URLAUBSVERWALTUNG_DB_NAME}
      - POSTGRES_USER=\${URLAUBSVERWALTUNG_DB_USER}
      - POSTGRES_PASSWORD=\${URLAUBSVERWALTUNG_DB_PASSWORD}
    volumes:
      - \${URLAUBSVERWALTUNG_DB_DATA_LOCATION}:/var/lib/postgresql
    healthcheck:
      test: ["CMD", "pg_isready", "-U", "\${URLAUBSVERWALTUNG_DB_USER}"]
      interval: 10s
      timeout: 5s
      retries: 5
      start_period: 20s

  urlaubsverwaltung:
    container_name: "urlaubsverwaltung_${system_user}"
    image: urlaubsverwaltung/urlaubsverwaltung:\${URLAUBSVERWALTUNG_VERSION}
    restart: unless-stopped
    depends_on:
      urlaubsverwaltung_db:
        condition: service_healthy
    ports:
      - "127.0.0.1:\${URLAUBSVERWALTUNG_HTTP_PORT}:8080"
    extra_hosts:
      - "\${URLAUBSVERWALTUNG_DOMAIN}=${server_ip}"
    networks:
      - default
      - keycloak_default
    environment:
      - JAVA_TOOL_OPTIONS=-Xms64m -Xmx256m
      - SERVER_FORWARD_HEADERS_STRATEGY=native
      - SERVER_SERVLET_CONTEXT_PATH=/urlaubsverwaltung # Urlaubsverwaltung is served under /urlaubsverwaltung/ so it must generate correct links

      # PostgreSQL
      - SPRING_DATASOURCE_URL=jdbc:postgresql://urlaubsverwaltung_db:5432/\${URLAUBSVERWALTUNG_DB_NAME}
      - SPRING_DATASOURCE_USERNAME=\${URLAUBSVERWALTUNG_DB_USER}
      - SPRING_DATASOURCE_PASSWORD=\${URLAUBSVERWALTUNG_DB_PASSWORD}

      # OIDC client registration
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_ID=\${OIDC_CLIENT_ID}
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_SECRET=\${OIDC_CLIENT_SECRET}
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_NAME=Keycloak
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_SCOPE=openid,profile,email
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_AUTHORIZATION_GRANT_TYPE=authorization_code
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_REDIRECT_URI=https://\${URLAUBSVERWALTUNG_DOMAIN}/urlaubsverwaltung/login/oauth2/code/default
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_PROVIDER=default
      - SPRING_SECURITY_OAUTH2_CLIENT_REGISTRATION_DEFAULT_CLIENT_AUTHENTICATION_METHOD=client_secret_basic

      # Authorization URI override - the browser is redirected to the PUBLIC HTTPS URL, not the internal Docker alias (which the browser can't reach)
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_AUTHORIZATION_URI=https://\${URLAUBSVERWALTUNG_DOMAIN}/realms/urlaubsverwaltung/protocol/openid-connect/auth
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_ISSUER_URI=https://\${URLAUBSVERWALTUNG_DOMAIN}/realms/urlaubsverwaltung

      # Back-channel calls go to the internal Docker alias (no TLS, faster)
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_TOKEN_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/token
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_JWK_SET_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/certs
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_USER_INFO_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/userinfo
      - SPRING_SECURITY_OAUTH2_CLIENT_PROVIDER_DEFAULT_USER_NAME_ATTRIBUTE=preferred_username

      # Resource server - issuer must match the "iss" claim Keycloak puts in JWTs (public URL, no trailing slash)
      - SPRING_SECURITY_OAUTH2_RESOURCESERVER_JWT_ISSUER_URI=https://\${URLAUBSVERWALTUNG_DOMAIN}/realms/urlaubsverwaltung
      - SPRING_SECURITY_OAUTH2_RESOURCESERVER_JWT_JWK_SET_URI=http://keycloak:8080/realms/urlaubsverwaltung/protocol/openid-connect/certs

      # Mail
      - UV_MAIL_FROM=\${MAIL_FROM}
      - UV_MAIL_REPLY_TO=\${MAIL_FROM}
      - UV_MAIL_FROM_DISPLAY_NAME=\${MAIL_FROM_NAME}
      - UV_MAIL_APPLICATION_URL=https://\${URLAUBSVERWALTUNG_DOMAIN}/urlaubsverwaltung
      - UV_CALENDAR_ORGANIZER=\${MAIL_FROM}
      - SPRING_MAIL_HOST=\${MAIL_HOST}
      - SPRING_MAIL_PORT=\${MAIL_PORT}
      - SPRING_MAIL_USERNAME=\${MAIL_USERNAME}
      - SPRING_MAIL_PASSWORD=\${MAIL_PASSWORD}
      - SPRING_MAIL_PROPERTIES_MAIL_SMTP_AUTH=true
      - SPRING_MAIL_PROPERTIES_MAIL_SMTP_STARTTLS_ENABLE=true

      # Launchpad
      - SPRING_APPLICATION_JSON={"launchpad":{"name-default-locale":"de","apps":[{"url":"https://${subdomain}.${domain}/zeiterfassung/","name":{"de":"Zeiterfassung","en":"Time Tracking"},"icon":"data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCI+PGNpcmNsZSBjeD0iMTIiIGN5PSIxMiIgcj0iMTAiIGZpbGw9Im5vbmUiIHN0cm9rZT0iIzQyOTJmNCIgc3Ryb2tlLXdpZHRoPSIyIi8+PGxpbmUgeDE9IjEyIiB5MT0iNyIgeDI9IjEyIiB5Mj0iMTIiIHN0cm9rZT0iIzQyOTJmNCIgc3Ryb2tlLXdpZHRoPSIyIiBzdHJva2UtbGluZWNhcD0icm91bmQiLz48bGluZSB4MT0iMTIiIHkxPSIxMiIgeDI9IjE2IiB5Mj0iMTQiIHN0cm9rZT0iIzQyOTJmNCIgc3Ryb2tlLXdpZHRoPSIyIiBzdHJva2UtbGluZWNhcD0icm91bmQiLz48L3N2Zz4="}]}}

      # SpringDoc
      - SPRINGDOC_API_DOCS_ENABLED=false
      - SPRINGDOC_SWAGGER_UI_ENABLED=false

      # Logging
      - LOGGING_LEVEL_ORG_SPRINGFRAMEWORK_SECURITY=WARN

networks:
  default:
  keycloak_default:
    external: true

EOF
```

### Environment File

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.urlaubsverwaltung"
URLAUBSVERWALTUNG_VERSION=$(curl -fsS "https://hub.docker.com/v2/repositories/urlaubsverwaltung/urlaubsverwaltung/tags?page_size=100" | grep -oE '"name": ?"[0-9]+\.[0-9]+\.[0-9]+"' | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | sort -V | tail -n1)
URLAUBSVERWALTUNG_HTTP_PORT=${urlaubsverwaltung_http_port}
URLAUBSVERWALTUNG_DOMAIN=${subdomain}.${domain}

URLAUBSVERWALTUNG_DB_NAME=${urlaubsverwaltung_db_name}
URLAUBSVERWALTUNG_DB_USER=${urlaubsverwaltung_db_user}
URLAUBSVERWALTUNG_DB_PASSWORD=${urlaubsverwaltung_db_password}

OIDC_CLIENT_ID=urlaubsverwaltung
OIDC_CLIENT_SECRET=${oidc_secret}

MAIL_HOST=${mail_host}
MAIL_PORT=${mail_port}
MAIL_USERNAME=${mail_username}
MAIL_PASSWORD=${mail_password}
MAIL_FROM=${mail_from}
MAIL_FROM_NAME="${mail_from_name}"

URLAUBSVERWALTUNG_DB_DATA_LOCATION=${domain_root_path}/domains/${subdomain}.${domain}/hr/urlaubsverwaltung/postgres

EOF

chmod 600 "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.urlaubsverwaltung"
```

### Start

```sh
# Create the database data directory
mkdir -p "${domain_root_path}/domains/${subdomain}.${domain}/hr/urlaubsverwaltung/postgres"

cd ${domain_root_path}/domains/${subdomain}.${domain}/hr
docker compose -f docker-compose.urlaubsverwaltung.yml --env-file .env.urlaubsverwaltung up -d --pull always

# Watch for successful startup ("Started UrlaubsverwaltungApplication")
docker logs urlaubsverwaltung_${system_user} -f | grep -i "started\|error\|oauth"
```

---

## Adding More Users

Two patterns: **employee** (both apps, standard access) and **HR admin** (full permissions including Urlaubsverwaltung admin and Zeiterfassung admin). Both create the user and assign roles in a single API call.

**Employee** - can request leave in Urlaubsverwaltung (`USER`) and clock in/out in Zeiterfassung (`ZEITERFASSUNG_USER`):

```sh
# Options (override via environment: CREATE_CSV=true ./script.sh)
CREATE_CSV="${CREATE_CSV:-false}"
CSV_FILE="${CSV_FILE:-new_employees.csv}"

# One row per employee: email|firstname|lastname
employees=$(cat <<'EOF'
email@website.com|Name|Lastname
EOF
)

base="http://localhost:${keycloak_http_port}"

get_token() {
  curl -s \
    -d "client_id=admin-cli&grant_type=password" \
    -d "username=${keycloak_admin_user}&password=${keycloak_admin_password}" \
    "$base/realms/master/protocol/openid-connect/token" \
    | python3 -c "import sys,json; print(json.load(sys.stdin)['access_token'])"
}

# create the CSV with a header only if enabled
if [ "$CREATE_CSV" = "true" ]; then
  echo "email,firstname,lastname,temp_password" > "$CSV_FILE"
  chmod 600 "$CSV_FILE"   # it contains passwords
fi

while IFS='|' read -r new_email new_firstname new_lastname; do
  [ -z "$new_email" ] && continue

  # trim whitespace
  new_email=$(echo "$new_email" | xargs)
  new_firstname=$(echo "$new_firstname" | xargs)
  new_lastname=$(echo "$new_lastname" | xargs)

  # fresh token per user, so it can't expire
  TOKEN=$(get_token)
  [ -z "$TOKEN" ] && { echo "No token, aborting"; exit 1; }

  # random part + guaranteed upper/lower/digit/special
  new_password="$(openssl rand -base64 12 | tr -dc 'A-Za-z0-9')Aa1!"

  payload=$(python3 -c 'import json,sys; print(json.dumps({
    "username": sys.argv[1], "email": sys.argv[1],
    "firstName": sys.argv[2], "lastName": sys.argv[3],
    "enabled": True, "emailVerified": True,
    "credentials": [{"type":"password","value":sys.argv[4],"temporary":True}]}))' \
    "$new_email" "$new_firstname" "$new_lastname" "$new_password")

  response=$(curl -si -X POST \
    -H "Authorization: Bearer ${TOKEN}" \
    -H "Content-Type: application/json" \
    "$base/admin/realms/urlaubsverwaltung/users" -d "$payload")

  http_code=$(echo "$response" | head -n1 | awk '{print $2}')

  if [ "$http_code" = "201" ]; then
    user_id=$(echo "$response" | grep -i '^location:' | sed 's|.*/||' | tr -d '\r\n')

    # assign realm roles
    for r in USER ZEITERFASSUNG_USER; do
      role_json=$(curl -s -H "Authorization: Bearer ${TOKEN}" \
        "$base/admin/realms/urlaubsverwaltung/roles/$r")
      curl -s -X POST \
        -H "Authorization: Bearer ${TOKEN}" \
        -H "Content-Type: application/json" \
        "$base/admin/realms/urlaubsverwaltung/users/${user_id}/role-mappings/realm" \
        -d "[${role_json}]"
    done

    echo "==> Created: ${new_email} / temp password: ${new_password}"

    if [ "$CREATE_CSV" = "true" ]; then
      echo "${new_email},${new_firstname},${new_lastname},${new_password}" >> "$CSV_FILE"
    fi
  else
    echo "!! FAILED (${http_code}): ${new_email}"
    echo "$response" | tail -n1   # the error body from Keycloak
  fi
done <<< "$employees"

[ "$CREATE_CSV" = "true" ] && echo "==> CSV written to ${CSV_FILE}"
echo "==> Done"
```

---

## Cloudflare Zero Trust

Zeiterfassung is at `/zeiterfassung/` and is intended to be reachable from the office network without any Cloudflare Zero Trust challenge. Urlaubsverwaltung is reachable at `/urlaubsverwaltung/` and is restricted to office IP or explicitly whitelisted remote users. The root `/` redirects to `/zeiterfassung/`.

This restricts `hr.website.com/urlaubsverwaltung/*` so that:

- Requests from your **office IP** pass through without any challenge
- All other IPs see a **Cloudflare Zero Trust** login screen before reaching the app
- HR admins (who may work remotely) can be added to the Zero Trust policy

Cloudflare → `Zero Trust`.

### Policies

`Access controls` → `Policies` → `Add a policy`:

- HR Portal: `Policy name`: `HR Portal`. `Action`: `Allow`. `Session duration`: `Same as application session duration`. `Policy rules` → `Include`: `Selector is...`: `Emails` or `IP ranges`: `1.2.3.4`.
- ACME Challenge Passthrough: `Policy name`: `ACME Challenge Passthrough`. `Action`: `Bypass`. `Session duration`: `Same as application session duration`. `Policy rules` → `Include`: `Everyone`.

### Applications

`Access controls` → `Applications` → `Create new application` → `Self-hosted and private` → `Public DNS` → `Continue with Self-hosted and private`:

- HR Portal: `Application name`: `HR Portal`. `Session Duration`: `1 month`. `Public hostname`: `hr.website.com`. `Access policies`: `Select existing policies`: `HR Portal`.
- HR Portal ACME Challenge Passthrough: `Application name`: `HR Portal ACME Challenge Passthrough`. `Session Duration`: `24 hours`. `Public hostname`: `hr.website.com/.well-known/acme-challenge/*`. `Access policies`: `Select existing policies`: `ACME Challenge Passthrough`.

### Cloudflare Caching

Cloudflare → Website → `Caching` → `Cache Rules`.

1. Cache Bypass

- `Rule name`: `Cache Bypass - HR Portal`.
- `If incoming requests match...`: `(starts_with(http.host, "hr."))`
- `Then...`: `Bypass cache`.
- `Browser TTL`: `Respect origin TTL`.
- `Place at`: `Last`.

#### Dynamic IP

##### Lists

Cloudflare → `Zero Trust` →`Reuseable components` →`Lists` →`Create manual list`:

- `List name`: `Office IP`.
- `List type`: `IP addresses`.
- `Add entry`: Current IPv4/32 (Placeholder as it will get overwritten later).

Press `Save`.

Get `Account ID` and `List ID`: Go back into the list, from the URL: `https://dash.cloudflare.com/<account_id>/one/reusable-components/lists/<list_id>`.

##### Policies

`Access controls` → `Policies` → `Add a policy`:

- HR Portal IP Bypass: `Policy name`: `HR Portal IP Bypass`. `Action`: `Bypass`. `Session duration`: `Same as application session duration`. `Policy rules` → `Include`: `Selector is...`: `IP list`: `Office IP`.

##### Token

Dashboard → Profile Icon → `My Profile` → `API Tokens` → `Create Token` → `Create Custom Token` → `Get started`:

- `Token name`: `Office IP Fetch`.
- `Permissions`: `Account` → `Zero Trust` → `Edit`.
- `Account Resources`: `Include` → Select specific account only.

Create and copy the token.

##### Worker

Dashboard → `Compute` → `Workers & Pages` → `Create application` → `Start with Hello World!`:

- `Worker name`: `ip-sync.<your-subdomain>.workers.dev`.

Press `Deploy`.

`Settings` → `Runtime variables and secrets` → `Add variable`:

- `ACCOUNT_ID`: `<account_id>`.
- `LIST_ID`: `<list_id>`.
- `CF_API_TOKEN`: Scoped API token. Enable `Secret`.
- `SHARED_SECRET`: Random key/passphrase. Enable `Secret`.

`Edit code` → `workers.js`:

```js
export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const ip = url.searchParams.get('ip');
    const key = url.searchParams.get('key');

    if (key !== env.SHARED_SECRET) {
      return new Response('Forbidden', { status: 403 });
    }
    if (!ip || !/^[0-9a-fA-F.:]+$/.test(ip)) {
      return new Response('Bad IP', { status: 400 });
    }

    const cidr = ip.includes(':') ? `${ip}/128` : `${ip}/32`;

    const res = await fetch(`https://api.cloudflare.com/client/v4/accounts/${env.ACCOUNT_ID}/gateway/lists/${env.LIST_ID}`, {
      method: 'PUT',
      headers: {
        Authorization: `Bearer ${env.CF_API_TOKEN}`,
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        name: 'Office IP',
        items: [{ value: cidr }],
      }),
    });

    const body = await res.text();
    return new Response(res.ok ? 'OK' : `Error: ${body}`, {
      status: res.ok ? 200 : 502,
    });
  },
};
```

Press `Deploy it`.

Test: `https://ip-sync.<your-subdomain>.workers.dev/update?ip=100.100.100.1&key=SHARED_SECRET`.

##### Router

Open FRITZ!Box admin UI: `http://fritz.box`.

Prevent LAN devices from obtaining IPv6: `Home Network` → `Network` → `Network Settings` → `Advanced Network Settings` → `Change Advanced Network Settings` → `IPv6`:

- Disable `Also announce DNSv6 server via router advertisement (RFC 5006)`.
- Disable `Router advertisement enabled in the LAN`.
- Enable `Disable DHCPv6 server in the FRITZ!Box`.

Enable DynDNS: `Internet` → `Permit Access` → `DynDNS` → Enable `DynDNS enabled`:

- Update URL: `https://ip-sync.<your-subdomain>.workers.dev/update?ip=<ipaddr>&key=YOUR_SHARED_SECRET`.
- Domain names: `office.local`.
- Username: `dummy`.
- Password: `dummy`.

Test: `Internet` → `Online Monitor` → `Connection Details` → `Reconnect`. Check if the `Office IP` Cloudflare List was updated.

---

## Nginx Directives

### /etc/nginx/sites-available/hr.website.com.conf

```nginx
server {
    # ...

    # Keycloak - public OIDC endpoints only (/realms/, /resources/, /js/)
    location ~* ^/(realms|resources|js)/ {
        proxy_pass http://127.0.0.1:8090;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $http_cf_connecting_ip;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
    }

    # Keycloak admin console - blocked from public internet
    location /admin/ {
        proxy_pass http://127.0.0.1:8090/admin/;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $http_cf_connecting_ip;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
    }

    # Zeiterfassung - time tracking
    location /zeiterfassung/ {
        proxy_pass http://127.0.0.1:8011;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $http_cf_connecting_ip;
        proxy_set_header X-Forwarded-Prefix /zeiterfassung;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
        client_max_body_size 16M;
    }

    # Urlaubsverwaltung - leave management
    location /urlaubsverwaltung/ {
        proxy_pass http://127.0.0.1:8010;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $http_cf_connecting_ip;
        proxy_set_header X-Forwarded-Prefix /urlaubsverwaltung;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
        client_max_body_size 16M;
    }

    # Root redirect → Zeiterfassung
    location = / {
        return 301 /zeiterfassung/;
    }

}
```

```sh
# Restart Nginx
nginx -t && systemctl reload nginx
```

---

## Settings

### Keycloak

`Keycloak` → `Manage realms` → `urlaubsverwaltung` → `Users` → Choose the user and update the `Email` field (the username follows automatically). Keep `Email verified` on.

### Zeiterfassung

`Persons` → HR manager → `Permissions` → Enable all permissions.

`Settings` → `Festschreiben von Zeiteinträgen` → Enable `Enable time entry locking`.

### Urlaubsverwaltung

Roles to HR manager: `Company` → `Employees` → Select HR manager → `Account` → `Permissions` → `Edit` → Tick: `User`, `Department Head`, `Boss`, `Office`, `Management of sick notes`, `Manage absences`.

Create a department and assign an approver: `Company` → `Departments` → `New department`. Set a name, then define `is department head` for specific user(s).

`Settings` → `Absences`:

- `Sick notes settings` → Enable `Users can enter sick notes themselves`.
- `Automatic reminder for waiting absences` → Enable `Automatic reminder function`.

Notifications: User → `Notifications` → `E-Mail Notifications` → `Departments`:

- HR manager: `Absences of my colleagues` → Enable `Submissions`, `Reminder for waiting absences to be approved`; Disable `Approvals and cancellations`.
- HR manager: `Sick notes from my colleagues` → Enable `Created sick notes`, `Submissions`, `Accepted Sick Notes`, `Edited Sick Notes`.

`Settings` → `Overtime`:

- Enable `Activate overtime management`.
- Enable `Activate overtime transfer`.

---

## Data Sync Between Zeiterfassung and Urlaubsverwaltung

Three independent, one-directional scripts. Neither app's code or container is touched.

| Script                                                | Direction                         | Syncs                                                                  | Needs Keycloak?                      |
| ----------------------------------------------------- | --------------------------------- | ---------------------------------------------------------------------- | ------------------------------------ |
| `urlaubsverwaltung_zeiterfassung_sync_absences.py`    | Urlaubsverwaltung → Zeiterfassung | approved absences, sick leave, overtime reduction and company closures | Yes (sync-bot)                       |
| `urlaubsverwaltung_zeiterfassung_sync_user_status.py` | Urlaubsverwaltung → Zeiterfassung | active / deactivated status of employees                               | Yes (sync-bot)                       |
| `zeiterfassung_urlaubsverwaltung_sync_overtime.py`    | Zeiterfassung → Urlaubsverwaltung | worked-hours-derived overtime                                          | Yes (sync-bot, public holidays only) |

Zeiterfassung has no REST API to integrate against for the Zeiterfassung → Urlaubsverwaltung direction - confirmed directly: `/zeiterfassung/api/...` redirects to Keycloak's browser login (`/oauth2/authorization/default`), which is Spring Security's default behavior for any unmapped path, not a `401` from a real resource server. So the overtime sync reads Zeiterfassung's and writes Urlaubsverwaltung's Postgres database directly; it only calls Urlaubsverwaltung's API to read each employee's public holidays.

**Absence sync** only syncs finalized absences - vacation requests need `ALLOWED`/`ALLOWED_CANCELLATION_REQUESTED`, sick notes (`Krank` and `Kind krank`) need `ACTIVE` (they don't share vacation's approval workflow). Each absent day becomes one Zeiterfassung row; two half-day absences of the same category on one day are merged into one full-day row. An overtime reduction row carries that day's share of the request (Urlaubsverwaltung's `durationShares`), not the total of the request. Rows of cancelled or shortened requests are deleted in the same transaction. It also upserts the configured rows into Zeiterfassung's `absence_type` lookup table; a row with no matching type is silently dropped by the app. Company closures are fetched from `/api/company-closures` and synced separately into `company_vacation`, so e.g. an afternoon Christmas Eve closure and a morning leave together reduce an eight-hour day to zero. The endpoint must be available in the installed Urlaubsverwaltung version. Syncing closures does not change the `OTHER` category of paid leave.

Closure rows are updated or removed only within the configured sync window; older rows remain as history. If an overlapping company vacation from another integration exists, the sync stops with an error instead of double-counting it. Do not run this closure sync concurrently with Zeiterfassung's RabbitMQ company-vacation integration.

Urlaubsverwaltung handles vacation-balance deductions. A closure configured as `keine - Betriebsruhe ohne Abzug` syncs as a company-wide closure; choosing `Betriebsurlaub`, `Erholungsurlaub`, or another vacation-deducting type instead generates individual vacation applications in Urlaubsverwaltung. Approved applications of every category sync automatically, including new custom types. The absences API provides the type ID and category, but not the label or color, so previously unknown types are registered in Zeiterfassung in yellow with a generic label of their category (e.g. `Urlaub` / `Vacation`, `Sonstige Abwesenheit` / `Other absence`). Existing type labels are preserved; to use the exact custom label and color, add the type to `ZF_ABSENCE_TYPE_UPSERTS`. If a type ID is registered under two categories, the sync stops, because Zeiterfassung looks types up by ID only.

**Overtime sync** writes one external overtime row per person and day with `worked - should`, calculated like Zeiterfassung's own day view:

- `worked`: work entries minus breaks according to Zeiterfassung's `Subtract break from time entry` setting (without it, break entries are not subtracted).
- `should`: each person's real per-weekday contracted hours from Zeiterfassung's `working_time` (not a flat assumption), 0 on public holidays, reduced by absences, company closures and the day's overtime reduction. Urlaubsverwaltung deducts the overtime reduction itself, so it is not counted twice.
- Working days without any time entry count as minus hours, starting with the person's first time entry.

People are matched by their Keycloak subject (stored by both apps on login), falling back to email for people who haven't logged in to Urlaubsverwaltung yet. Unchanged rows are not rewritten.

### Known limitations

- Email-based matching between the two apps (both share one Keycloak realm). Each app refreshes its own local copy of a person's email immediately on that person's next login to that specific app - not on Keycloak's own email change itself, and not synchronized between the two apps. So a changed email only affects matching for the (usually short) window between the Keycloak change and that person's next login to whichever app they haven't opened yet since.
- Email-based matching applies to the absence and user status syncs only; Urlaubsverwaltung's API does not expose the Keycloak subject.
- Overtime sync overwrites (not conflicts with) any existing external overtime row on the same `(person, date, date, external=true)` key, but never touches manually-entered (`external=false`) rows.
- Overtime sync skips a person (exit code 1) while a multi-day overtime reduction row from another source overlaps the window; rows written by the absence sync are always single-day.
- Overtime sync only recalculates the last `SYNC_WINDOW_PAST_DAYS` days (ending `SYNC_MIN_DAYS_AGO` days before today). Time entries corrected in Zeiterfassung after that are not picked up unless the one-off recalculation below is run.
- Urlaubsverwaltung carries the overtime balance into the next year automatically. Paid-out overtime is booked manually in Urlaubsverwaltung as a reducing overtime entry (requires `Überstundenabbau ohne Antrag aktivieren`); the sync never touches manual entries.
- Runs as plain cron jobs - no restart-on-crash beyond cron's own schedule; failures only surface in the log files.

### Sync Bot (Urlaubsverwaltung → Zeiterfassung)

Dedicated client + user for all three sync scripts, separate from the browser client real users log in through. Needs its own protocol mappers copied from the browser client, or its tokens are valid but UV's API still 403s (Urlaubsverwaltung reads authorities from a flat "roles" claim and checks "aud", neither of which exist on a token by default).

#### Create User

```sh
KEYCLOAK_TOKEN=$(curl -s \
  -d "client_id=admin-cli&grant_type=password" \
  -d "username=${keycloak_admin_user}&password=${keycloak_admin_password}" \
  http://localhost:${keycloak_http_port}/realms/master/protocol/openid-connect/token \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['access_token'])")

# Client - confidential, password-grant only, no browser login flow
curl -s -o /dev/null -w "HTTP %{http_code}\n" \
  -H "Authorization: Bearer ${KEYCLOAK_TOKEN}" \
  -H "Content-Type: application/json" \
  http://localhost:${keycloak_http_port}/admin/realms/urlaubsverwaltung/clients \
  -d "{
    \"clientId\":                  \"${sync_client_id}\",
    \"enabled\":                   true,
    \"protocol\":                  \"openid-connect\",
    \"publicClient\":              false,
    \"standardFlowEnabled\":       false,
    \"directAccessGrantsEnabled\": true,
    \"serviceAccountsEnabled\":    false,
    \"secret\":                    \"${sync_client_secret}\"
  }"

# Copy the browser client's dedicated protocol mappers (audience + realm-roles-to-authorities + groups)
BROWSER_CLIENT_UUID=$(curl -s -H "Authorization: Bearer ${KEYCLOAK_TOKEN}" \
  "http://localhost:${keycloak_http_port}/admin/realms/urlaubsverwaltung/clients?clientId=urlaubsverwaltung" \
  | python3 -c "import sys,json; print(json.load(sys.stdin)[0]['id'])")

SYNC_CLIENT_UUID=$(curl -s -H "Authorization: Bearer ${KEYCLOAK_TOKEN}" \
  "http://localhost:${keycloak_http_port}/admin/realms/urlaubsverwaltung/clients?clientId=${sync_client_id}" \
  | python3 -c "import sys,json; print(json.load(sys.stdin)[0]['id'])")

curl -s -H "Authorization: Bearer ${KEYCLOAK_TOKEN}" \
  "http://localhost:${keycloak_http_port}/admin/realms/urlaubsverwaltung/clients/${BROWSER_CLIENT_UUID}/protocol-mappers/models" \
  | python3 -c "import sys,json; m=json.load(sys.stdin); [x.pop('id',None) for x in m]; [print(json.dumps(x)) for x in m]" \
  > /tmp/uv_sync_bot_mappers.jsonl

while IFS= read -r mapper_json; do
  curl -s -o /dev/null -w "HTTP %{http_code}\n" \
    -X POST -H "Authorization: Bearer ${KEYCLOAK_TOKEN}" -H "Content-Type: application/json" \
    "http://localhost:${keycloak_http_port}/admin/realms/urlaubsverwaltung/clients/${SYNC_CLIENT_UUID}/protocol-mappers/models" \
    -d "${mapper_json}"
done < /tmp/uv_sync_bot_mappers.jsonl
rm -f /tmp/uv_sync_bot_mappers.jsonl

# Bot user - password + HR group assigned in one call, same pattern as first_user_email
curl -s -o /dev/null -w "HTTP %{http_code}\n" \
  -H "Authorization: Bearer ${KEYCLOAK_TOKEN}" \
  -H "Content-Type: application/json" \
  http://localhost:${keycloak_http_port}/admin/realms/urlaubsverwaltung/users \
  -d "{
    \"username\":      \"${sync_bot_username}@${subdomain}.${domain}\",
    \"email\":         \"${sync_bot_username}@${subdomain}.${domain}\",
    \"firstName\":     \"Sync\",
    \"lastName\":      \"Bot\",
    \"enabled\":       true,
    \"emailVerified\": true,
    \"groups\":        [\"${keycloak_user_group}\"],
    \"credentials\":   [{\"type\":\"password\",\"value\":\"${sync_bot_password}\",\"temporary\":false}]
  }"

echo "==> Sync bot ready: ${sync_bot_username}@${subdomain}.${domain}"
```

Log in once at `https://${subdomain}.${domain}/urlaubsverwaltung/` as `${sync_bot_username}@${subdomain}.${domain}`, so Urlaubsverwaltung creates the person itself (correct `person_id_seq` ID, tenant and Keycloak subject as username). Then grant the `OFFICE` role - either in Urlaubsverwaltung (`Personen` → `Sync Bot` → `Berechtigungen`) or with:

```sh
docker exec -i urlaubsverwaltung_postgres_${system_user} psql \
  -U "${urlaubsverwaltung_db_user}" \
  -d "${urlaubsverwaltung_db_name}" <<EOF
-- person_permissions has no unique constraint, so NOT EXISTS keeps reruns from adding duplicates
INSERT INTO person_permissions (person_id, permissions)
SELECT id, 'OFFICE' FROM person p
WHERE lower(email) = lower('${sync_bot_username}@${subdomain}.${domain}')
  AND NOT EXISTS (SELECT 1 FROM person_permissions pp WHERE pp.person_id = p.id AND pp.permissions = 'OFFICE');
EOF
```

If the bot was created with an earlier version of this guide (direct `INSERT INTO person` with `MAX(id) + 1`), repair the ID sequence once, or the next new employee's first login can fail with a duplicate key:

```sh
docker exec -i urlaubsverwaltung_postgres_${system_user} psql \
  -U "${urlaubsverwaltung_db_user}" \
  -d "${urlaubsverwaltung_db_name}" \
  -c "SELECT setval('person_id_seq', GREATEST((SELECT MAX(id) FROM person), (SELECT last_value FROM person_id_seq)));"
```

#### Environment File

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.urlaubsverwaltung_zeiterfassung_sync_absences"
UV_BASE_URL=http://localhost:${urlaubsverwaltung_http_port}/urlaubsverwaltung
KEYCLOAK_TOKEN_URL=http://localhost:${keycloak_http_port}/realms/urlaubsverwaltung/protocol/openid-connect/token
UV_OIDC_CLIENT_ID=${sync_client_id}
UV_OIDC_CLIENT_SECRET=${sync_client_secret}
SYNC_BOT_USERNAME=${sync_bot_username}@${subdomain}.${domain}
SYNC_BOT_PASSWORD=${sync_bot_password}

ZF_DB_HOST=localhost
ZF_DB_PORT=5433
ZF_DB_NAME=${zeiterfassung_db_name}
ZF_DB_USER=${zeiterfassung_db_user}
ZF_DB_PASSWORD=${zeiterfassung_db_password}
ZF_TENANT_ID=default

SYNC_WINDOW_PAST_DAYS=45
SYNC_WINDOW_FUTURE_DAYS=120

EOF

chmod 600 "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.urlaubsverwaltung_zeiterfassung_sync_absences"
```

#### Install & Schedule

```sh
cd ${domain_root_path}/domains/${subdomain}.${domain}/hr

python3 -m venv .venv
.venv/bin/pip install --quiet requests psycopg2-binary

# Quick manual test run (DRY_RUN=1 logs everything and writes nothing; set DRY_RUN=0 to write)
set -a; source .env.urlaubsverwaltung_zeiterfassung_sync_absences; set +a
DRY_RUN=1 SYNC_WINDOW_PAST_DAYS=45 SYNC_WINDOW_FUTURE_DAYS=120 .venv/bin/python3 urlaubsverwaltung_zeiterfassung_sync_absences.py

# Quick manual test run (DRY_RUN=1 logs everything and writes nothing; set DRY_RUN=0 to write)
set -a; source .env.urlaubsverwaltung_zeiterfassung_sync_absences; set +a
DRY_RUN=1 .venv/bin/python3 urlaubsverwaltung_zeiterfassung_sync_user_status.py

# Cron - Run every 2 hours from 08:00 to 20:00
# (crontab -l 2>/dev/null; echo "0 8-20/2 * * * set -a && . ${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.urlaubsverwaltung_zeiterfassung_sync_absences && set +a && ${domain_root_path}/domains/${subdomain}.${domain}/hr/.venv/bin/python3 ${domain_root_path}/domains/${subdomain}.${domain}/hr/urlaubsverwaltung_zeiterfassung_sync_absences.py >> ${domain_root_path}/domains/${subdomain}.${domain}/hr/urlaubsverwaltung_zeiterfassung_sync_absences.log 2>&1") | crontab -

# Cron - Run daily at 22:00
# (crontab -l 2>/dev/null; echo "0 22 * * * set -a && . ${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.urlaubsverwaltung_zeiterfassung_sync_absences && set +a && ${domain_root_path}/domains/${subdomain}.${domain}/hr/.venv/bin/python3 ${domain_root_path}/domains/${subdomain}.${domain}/hr/urlaubsverwaltung_zeiterfassung_sync_user_status.py >> ${domain_root_path}/domains/${subdomain}.${domain}/hr/urlaubsverwaltung_zeiterfassung_sync_user_status.log 2>&1") | crontab -

# Test
crontab -l 2>/dev/null | grep -E "(urlaubsverwaltung_zeiterfassung_sync_absences|urlaubsverwaltung_zeiterfassung_sync_user_status|zeiterfassung_urlaubsverwaltung_sync_overtime)\.py"
```

`Webmin` → `System` → `Log File Rotation` → `Add a new log file to rotate`:

- `Log files to rotate:` `/home/*/domains/hr.*/hr/*.log`.
- `Rotation schedule`: `Weekly`.

### Sync Overtime (Zeiterfassung → Urlaubsverwaltung)

Reads worked hours directly from Zeiterfassung's Postgres and writes them as external overtime rows directly into Urlaubsverwaltung's Postgres (confirmed Zeiterfassung has no callable REST API for this; `/zeiterfassung/api/...` just redirects to browser login, not a resource-server 401). Uses the same sync-bot as the absence sync to read public holidays from Urlaubsverwaltung's API.

#### Environment File

```sh
cat <<EOF > "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.zeiterfassung_urlaubsverwaltung_sync_overtime"
ZF_DB_HOST=localhost
ZF_DB_PORT=5433
ZF_DB_NAME=${zeiterfassung_db_name}
ZF_DB_USER=${zeiterfassung_db_user}
ZF_DB_PASSWORD=${zeiterfassung_db_password}
ZF_TENANT_ID=default
ZF_TIMEZONE=Europe/Berlin

UV_DB_HOST=localhost
UV_DB_PORT=5434
UV_DB_NAME=${urlaubsverwaltung_db_name}
UV_DB_USER=${urlaubsverwaltung_db_user}
UV_DB_PASSWORD=${urlaubsverwaltung_db_password}
UV_TENANT_ID=default

UV_BASE_URL=http://localhost:${urlaubsverwaltung_http_port}/urlaubsverwaltung
KEYCLOAK_TOKEN_URL=http://localhost:${keycloak_http_port}/realms/urlaubsverwaltung/protocol/openid-connect/token
UV_OIDC_CLIENT_ID=${sync_client_id}
UV_OIDC_CLIENT_SECRET=${sync_client_secret}
SYNC_BOT_USERNAME=${sync_bot_username}@${subdomain}.${domain}
SYNC_BOT_PASSWORD=${sync_bot_password}

SYNC_MIN_DAYS_AGO=2
SYNC_WINDOW_PAST_DAYS=45

EOF

chmod 600 "${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.zeiterfassung_urlaubsverwaltung_sync_overtime"
```

#### Install & Schedule

Reuses the same venv as the absence sync - only `psycopg2-binary` is needed, already installed there.

```sh
cd ${domain_root_path}/domains/${subdomain}.${domain}/hr

# Quick manual test run (DRY_RUN=1 logs every day's value and writes nothing; set DRY_RUN=0 to write)
# For a one-off recalculation of a longer period (e.g. after corrections older than the window), raise SYNC_WINDOW_PAST_DAYS (e.g. 130) and run after the period is over with SYNC_MIN_DAYS_AGO=0
set -a; source .env.zeiterfassung_urlaubsverwaltung_sync_overtime; set +a
DRY_RUN=1 SYNC_WINDOW_PAST_DAYS=45 SYNC_MIN_DAYS_AGO=2 .venv/bin/python3 zeiterfassung_urlaubsverwaltung_sync_overtime.py

# Cron - Run daily at 03:00
# (crontab -l 2>/dev/null; echo "0 3 * * * set -a && . ${domain_root_path}/domains/${subdomain}.${domain}/hr/.env.zeiterfassung_urlaubsverwaltung_sync_overtime && set +a && ${domain_root_path}/domains/${subdomain}.${domain}/hr/.venv/bin/python3 ${domain_root_path}/domains/${subdomain}.${domain}/hr/zeiterfassung_urlaubsverwaltung_sync_overtime.py >> ${domain_root_path}/domains/${subdomain}.${domain}/hr/zeiterfassung_urlaubsverwaltung_sync_overtime.log 2>&1") | crontab -

# Test
crontab -l 2>/dev/null | grep -E "(urlaubsverwaltung_zeiterfassung_sync_absences|urlaubsverwaltung_zeiterfassung_sync_user_status|zeiterfassung_urlaubsverwaltung_sync_overtime)\.py"
```

`Webmin` → `System` → `Log File Rotation` → `Add a new log file to rotate`:

- `Log files to rotate:` `/home/*/domains/hr.*/hr/*.log`.
- `Rotation schedule`: `Weekly`.

---

## Update User's Email Address

### Keycloak

`Keycloak` → `Manage realms` → `urlaubsverwaltung` → `Users` → Choose the user and update the `Username` and `Email` fields.

### Zeiterfassung

```sh
docker exec -it "zeiterfassung_postgres_${system_user}" psql -U "${zeiterfassung_db_user}" -d "${zeiterfassung_db_name}"
```

```sql
BEGIN;

UPDATE tenant_user
SET email = 'email_new@website.com'
WHERE email = 'email_old@website.com' AND deleted_at IS NULL;

-- Should say UPDATE 1. If it says anything else, run ROLLBACK;
SELECT id, uuid, given_name, family_name, email FROM tenant_user
WHERE email = 'email_new@website.com';

COMMIT;
```

```sql
exit
```

### Urlaubsverwaltung

```sh
docker exec -it "urlaubsverwaltung_postgres_${system_user}" psql -U "${urlaubsverwaltung_db_user}" -d "${urlaubsverwaltung_db_name}"
```

```sql
BEGIN;

UPDATE person
SET email = 'email_new@website.com'
WHERE email = 'email_old@website.com';

-- Should say UPDATE 1. If it says anything else, run ROLLBACK;
SELECT id, username, email, first_name, last_name FROM person
WHERE email = 'email_new@website.com';

COMMIT;
```

```sql
exit
```

---

## Tests

```sh
cd ${domain_root_path}/domains/${subdomain}.${domain}/hr
```

```sh
docker exec -it "zeiterfassung_postgres_${system_user}" psql -U "${zeiterfassung_db_user}" -d "${zeiterfassung_db_name}"
# docker exec -i "zeiterfassung_postgres_${system_user}" psql -U "${zeiterfassung_db_user}" -d "${zeiterfassung_db_name}" -v email=email@website.com -v from=2026-01-01 -v to=2026-12-31 < zeiterfassung_monthly_report.sql
```

```sql
-- Fetch active users
SELECT
    id,
    uuid,
    given_name,
    family_name,
    email,
    tenant_id,
    status
FROM tenant_user
WHERE deleted_at IS NULL
ORDER BY given_name, family_name;
```

```sql
-- Detect overlapping time entries
SELECT
    time_entry_1.owner,
    tenant_user.email,
    tenant_user.given_name,
    tenant_user.family_name,
    time_entry_1.id AS entry1_id,
    time_entry_1.start AS entry1_start,
    time_entry_1.end AS entry1_end,
    time_entry_2.id AS entry2_id,
    time_entry_2.start AS entry2_start,
    time_entry_2.end AS entry2_end
FROM time_entry AS time_entry_1
JOIN time_entry AS time_entry_2
    ON time_entry_1.owner = time_entry_2.owner
   AND time_entry_1.id < time_entry_2.id
   AND time_entry_1.start < time_entry_2.end
   AND time_entry_1.end > time_entry_2.start
LEFT JOIN tenant_user
    ON time_entry_1.owner = tenant_user.uuid
ORDER BY time_entry_1.start DESC;
```

```sql
-- Pause time entries
SELECT *
FROM time_entry
WHERE is_break IS TRUE;
```

## Uninstall

```sh
# cd ${domain_root_path}/domains/${subdomain}.${domain}/hr

# Stop and remove containers + volumes (order matters)
# docker compose -f docker-compose.keycloak.yml       --env-file .env.keycloak       down -v
# docker compose -f docker-compose.zeiterfassung.yml  --env-file .env.zeiterfassung  down -v
# docker compose -f docker-compose.urlaubsverwaltung.yml --env-file .env.urlaubsverwaltung down -v

# Remove all data
# rm -rf ${domain_root_path}/domains/${subdomain}.${domain}/hr

# Confirm
# docker ps
```
