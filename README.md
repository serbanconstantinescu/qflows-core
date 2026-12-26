# qflows

qflows is a self-hosted workflow automation platform. You draw a workflow on a canvas: a **trigger** that starts it and **steps** connected one after another, and qflows runs it each time the trigger fires: on a schedule, when an email or a web request arrives, when someone fills in a form or uploads a file, or when you press Run.

It is built on PHP and MongoDB, with plain JavaScript and Bootstrap in the browser, and runs on your own server.

## Strong points

- **A visual designer.** Add steps, connect them and set them up on a canvas. It saves as you work, shows errors before you run, and keeps drafts apart from published versions, which you can view and restore.
- **Triggers for every start:** Manual, Schedule, Webhook (signed requests, answers, retries), Form, File upload and Email (inbound, through Haraka).
- **Logic and data steps:** If, Switch, Loop, Merge, Set, Wait, Code, HTTP Request, emails, FTP / SFTP (with PGP and S/MIME), data tables and SQL databases (MySQL, PostgreSQL, SQL Server, Oracle, Firebird, ODBC).
- **People in the loop.** Forms start workflows, and *Human tasks* assign approvals and decisions to people, who answer them under *My tasks*.
- **AI built in.** AI steps work with Claude, OpenAI, Gemini, Mistral, or models you run yourself (Ollama, Lemonade, LM Studio, vLLM, LiteLLM). They take files (images, PDF, Office), give JSON answers, use tools (MCP servers such as a sandboxed web browser) and answer from your own content. As agents, they use the integrations' operations (read ones by default) and other workflows as tools, and wait for a person's approval (My tasks) before they change something.
- **Tests for AI steps.** Save a run as a test case, or write one: recorded tool results, or real read tools, so nothing is sent or changed. Check the JSON answer, the tools called, the text, or have a model judge it. Compare with the last run, require a pass to publish, and run the tests from Claude Code over MCP.
- **Agents people talk to.** A workflow with a Chat trigger gets a chat page (and an embeddable link); email and Microsoft Teams work too. Conversations carry over, older turns are summarized, and an agent can remember facts in a data table or a knowledge base. Approvals, limits and the audit log apply to everything it does.
- **Knowledge bases (RAG).** Files, web pages and texts are cut into chunks, embedded and searched by meaning and by words, from workflows and AI steps.
- **The Assistant** builds and changes workflows from a description in your own words. An **MCP server** lets AI assistants such as Claude Desktop and Claude Code work with a project.
- **Integrations** for Google (Drive, Sheets, Gmail, Calendar), Microsoft 365 (Outlook, OneDrive / SharePoint, Excel, Teams), LDAP directories and any HTTP API.
- **Safe expressions.** `{{ }}` expressions and the Code step use J, a safe JavaScript subset.
- **Secure by design.** Credentials are kept encrypted (OAuth connections, API keys, passwords) and never appear in a workflow. Roles and permissions are per project. Sign-in supports two-factor codes, LDAP and SAML single sign-on (Entra ID, Okta, Google Workspace, ADFS, Keycloak), and every action goes to an audit log.
- **Visible runs.** Every execution has its state, a log of what each step did, its variables and its error. Each project has a dashboard of what ran, failed, is running or is waiting.
- **Multi-account and extensible.** Accounts, projects and members, plans and limits, and a super-admin area. The installation's MCP servers (such as a web browser, in `mcp.json`) are offered to the AI steps. Plugins add inbound mail, a System AI paid with credits and registration, and new step types can be written in PHP.
- **One-command install** on AlmaLinux / Rocky / RHEL 9 (below), or a setup wizard in the browser on any Linux.

The full documentation is in the app, under Docs (`app/data/docs.json`).

## Installation

### Requirements

- PHP 8.1 or later (PHP-FPM and command line, same version), with the extensions `mongodb` (2.3.0+), `openssl`, `mbstring`, `curl`, `json`, `iconv`, `simplexml`, `zip`, `ctype` and `session`, plus `pcntl` and `posix` on the command line (the daemon)
- MongoDB (8.3 or later for knowledge bases)
- nginx with PHP-FPM, over HTTPS
- an SMTP server for outgoing email
- recommended: Node.js (inbound mail, the web browser MCP server), systemd and polkit (services), `ldap`, `zlib`, `bz2` and the `pdo_*` extensions of the databases you connect to

The installer and the browser setup check these and say what is missing.

### With the installer (AlmaLinux / Rocky / RHEL 9)

On a new AlmaLinux / Rocky / RHEL 9 server, as root, from any folder:

```sh
curl -fsSLO https://raw.githubusercontent.com/serbanconstantinescu/qflows-core/main/install.sh
sudo bash install.sh
```

It asks first:

- **the server**: the site's domain (its DNS record points to the server), the system user qflows runs as (its home holds the app), the repository and branch to install from
- **options**: MongoDB on this server (else the connection string of yours), a Let's Encrypt certificate (when the domain points here; else a self-signed one), the web browser for the AI steps, inbound email (and its domain), securing MongoDB (its own users, sign-in required), SELinux permissive (when it is enforcing)

Then it shows what it will do, asks to go on, and:

1. installs the packages that are missing: EPEL, Remi's PHP 8.5 with the app's extensions, nginx, MongoDB 8.3, Redis, certbot, Node.js (the newest stream of the distribution; for the web browser and inbound email)
2. creates the user and its home, and clones the repository there (with its submodules); the plugins in it (one per vendor: Microsoft, Google, the IT products, Romania's and the EU's services, ...) are listed in `plugins.json`, on (`app/v sys::plugins`; one set to `"enabled": false` there stays off). Before 0.99.1038 / 0.99.1039 ITOps, SAP, RegionalRO and RegionalEU had their own repositories: move an old clone of one out of `app/plugins/` before updating past 0.99.1037 (an old SAP clone stops the update); `sys::plugins` then replaces its `plugins.json` entry by its vendors'
3. writes php.ini, the app's PHP-FPM pool and logrotate (`setup/`), the certificate and the nginx site
4. sets up the app: it asks the database, the outgoing email and the first account (company or team, its owner); the app checks the answers itself (`app/v sys::validate`) and asks again when one is wrong
5. installs the options and the background services (the parts below)
6. creates the indexes, runs the data migrations (`app/v sys::indexes`, `sys::migrate`) and restarts PHP-FPM and the daemon

The firewall is not changed: open 80 and 443 (and 25 for inbound email). Run it again, e.g. `sudo bash /home/<user>/install.sh`, to add an option later: the app's settings and account are kept, and what is done is left as it is. It first offers to update the app's code from git (`<n> new commits`, as `update` below does it), then starts again from the new code; the parts below then update what they install.

### Updating

```sh
sudo /home/<user>/install.sh update    # the code to the newest version, then the plugins, indexes and migrations, and the restart
/home/<user>/install.sh status         # the version here and on GitHub, the daemon, tc-lib-pdf, MongoDB's sign-in; changes nothing
/home/<user>/install.sh help           # every command and its options

# one part only (below)
sudo /home/<user>/install.sh nginx     # nginx and the app's site
sudo /home/<user>/install.sh mongo     # MongoDB's users and sign-in
sudo /home/<user>/install.sh node      # Node.js
/home/<user>/install.sh pdf            # tc-lib-pdf, for the PDF document step (as the app's user)
```

`update` asks nothing and runs on any distribution. It fetches and checks every repository first (the app's, with its submodules, and MultiTenant's when it has its own) and only fast-forwards: a remote that cannot be reached, a commit made here, or a file changed here that the update changes too stops it before anything changes. A file that already has the update's content (a script copied by hand) does not stop it. A setting belongs in `app.env`, which git does not track. After the code it starts again from the new code for the rest: `sys::plugins`, tc-lib-pdf when it is missing, the indexes, the data migrations, the role of Haraka's MongoDB user, then PHP-FPM and the daemon restarted. Every step can be run again.

The setup in the browser (every address of the site while `app.env` is missing) does step 4 instead; run `install.sh` after it for the options and the services.

### The parts

`install.sh` runs them in this order; each can also be run alone, as root, from anywhere (each finds the app's folder from its own place). Each takes a command, and `status` shows its state:

| Script | Does | Needs |
|--------|------|-------|
| `sudo ./install.sh nginx` | nginx (when missing) and the app's site (`setup/nginx/site.conf`, filled in) over `<app>/etc/nginx.conf` (`/etc/nginx/conf.d/<user>.conf`); the changes shown, checked with `nginx -t`, then nginx reloaded, started at boot. `--dry-run` only shows the changes | `BASE_URL` in `app.env` (or `--server-name=`); the certificate in `<app>/ssl/` |
| `app/v sys::install` (as the app's user) | The app: the database indexes, the first account and its owner, `app.env` (the answers as JSON on stdin) | no `app.env` yet |
| `sudo scripts/haraka.sh install` | Haraka, for inbound mail, into `<app>/haraka` (its files stay the app's user's), and its unit `qflows-haraka` (one per server: port 25), started. Also `start`, `stop`, `restart`, `status` (the default), `uninstall` (the unit; the files stay) | `app.env`; `MAIL_INBOUND_DOMAIN` there (or `--domain=`); system-wide Node.js |
| `sudo ./install.sh mongo` | MongoDB users `nfn_admin`, `nfn_app`, `nfn_haraka`; their passwords into `app.env` (`MONGO_URI`, `HARAKA_MONGO_URI`) and, with Haraka, `haraka/config/nfn.ini`; then sign-in required (`/etc/mongod.conf`, mongod restarted) and the app's services restarted. `mongo users`, `mongo auth`: one of the two halves; `install.sh status` shows whether sign-in is on | `app.env`; MongoDB on this machine with authorization still off |
| `sudo scripts/daemon.sh install` | The workflow daemon's unit `qflows-daemon`, started, and the polkit rule that lets the Services page start / stop / restart the installation's units (`qflows-<name>`). One installation per server has the units: another one (e.g. a development copy) runs its daemon and browser by hand. Also `start`, `stop`, `restart`, `status` (the default: all the installation's services and the daemon's settings), `uninstall`. The daemon's settings are `DAEMON_<OPTION>` in `app.env` (see `app.env.example`): changed, restart it | polkit |
| `sudo ./install.sh node` | A system-wide Node.js and npm (20 or newer), for the web browser, Haraka and the network scanner: the distribution's (dnf: the newest `nodejs` module stream, or `--version=<major>`; apt-get), or nodejs.org's build into `/usr/local` (`--tarball`). One already there, new enough, is kept. On a machine without the app (the network scanner's), `install.sh` alone is enough | dnf or apt-get, or `curl` and `tar` |
| `./install.sh pdf` (as the app's user) | tc-lib-pdf, the PDF document step's library, at its newest release (or `--version=<x.y.z>`) into `app/pkgs/tc-lib-pdf`, with its fonts; `install.sh status` shows the version. The installer and `update` install it only when it is missing: run this to update it | `php`, `git`, `tar`; GitHub reachable |
| `sudo scripts/playwright.sh install` | The AI steps' web browser (Playwright MCP, its Chromium) as the unit `qflows-playwright`, and its entry in `mcp.json`. Also `start`, `stop`, `restart`, `status` (the default), `uninstall` | system-wide Node.js |

They can be run again: nothing already installed is overwritten (`haraka.sh` updates qflows's plugin). `install.sh mongo` too, while MongoDB does not require sign-in: it creates its users again with new passwords; once authorization is on, it stops.
The operators' MongoDB password is left in `<app>/.mongodb-admin` (root's): move it to a password manager and delete the file.

Options: `--dry-run` (`install.sh nginx`, `haraka.sh install`) prints what would be done; `--help` lists the others.
Check the services with `scripts/daemon.sh status`.

### Web server (nginx)

The app's nginx site is a template, `setup/nginx/site.conf` with `locations.conf` (the part Docker has too) in it: `install.sh nginx` fills in the app's folder (`@BASE@`), the host of `BASE_URL` (`@SERVER_NAME@`) and the port of the live events (`@PUSH_PORT@`) and writes it where `<app>/etc/nginx.conf` points (`/etc/nginx/conf.d/<user>.conf`; the link is made when missing).
It shows the changes first (`--dry-run`: only that), keeps the old file as `<user>.conf.bak-<time>`, and puts it back when `nginx -t` fails.
`/etc/nginx/nginx.conf` stays as the system installed it (it loads `conf.d/*.conf`). The certificate goes in `<app>/ssl/ssl.crt` and `ssl.key`.

### The templates: `setup/`

What `install.sh`, `docker.sh` and the scripts fill in or copy (`scripts/` holds only the scripts, `docker/` only what Docker alone uses):

- `php.ini`: the servers' (`install.sh`) and the Docker image's
- `php-packages.txt`: the PHP packages both install (the installer downloaded alone gets it from GitHub)
- `nginx/locations.conf`: the part of the site both have (compression, limits, static files, headers)
- `mongo_users.js`: the users and roles created by `install.sh mongo`, and by the Docker `mongo` container at its first start
- `playwright/`: the web browser's entry in `mcp.json` (`mcp-server.json`; the MCP servers, next to `app.env`: `./v mcpserver::list`) and its `@playwright/mcp` version (`version`), on servers and in Docker
- `nginx/site.conf`, `fpm-pool.conf`, `logrotate.conf`: the servers' nginx site, PHP-FPM pool and log rotation, written by `install.sh`
- `haraka/`: qflows's Haraka plugin and configuration, copied by `haraka.sh install` into `<app>/haraka` (`dkim/dkim_key_gen.sh`: DKIM keys)
- `tc-lib-pdf.php`: downloads tc-lib-pdf and the packages it needs, for `install.sh pdf`
- `nmap/`: the network scanner's wrapper, patch, Python packages and entry in `mcp.json`, used by `nmap.sh install`
- `cve-mcp/`: the CVE server's patch, Python packages and entry in `mcp.json`, used by `cve-mcp.sh install`

### With Docker Compose

On any Linux host with Docker Engine and its Compose plugin (2.24 or later). `docker.sh` (next to `install.sh`) is all you download: it fetches `docker/` and `setup/` from GitHub, and the app image clones the code itself, so no clone of the repository is needed:

```bash
mkdir qflows && cd qflows
curl -fsSLO https://raw.githubusercontent.com/serbanconstantinescu/qflows-core/main/docker.sh
bash docker.sh install                             # docker/ downloaded, asks (browser, host's Haraka, ports, ...), docker/.env, build, start
```

As n8n's: compose runs the app, its database, the browser and mailpit, which catches the outgoing mail (`http://127.0.0.1:8025`); **HTTPS is the operator's**, and so is real mail. The site is published on `127.0.0.1:8080` for your reverse proxy; inbound mail and real outgoing mail are your Haraka on the host (below, `--mail=host-haraka`). Then open the site (through the proxy): `/setup`.

In a clone of the repository `docker.sh` uses its `docker/` and `setup/` (never downloaded). The image clones `QFLOWS_REPO` at `QFLOWS_COMMIT`: the head of `QFLOWS_BRANCH` (`main`) when installed or updated.

Or step by step: `docker.sh setup [--mail=mailpit|host-haraka] [--browser=yes|no] [--code=image|working-tree]` asks what the options do not say (`docker.sh help` lists the commands and options) and writes `docker/.env` (an existing one gives the defaults and keeps its passwords; the compose files go in `COMPOSE_FILE`, so plain `docker compose` in `docker/` uses the same ones), then `build`, `start`; also `update` (`docker/` again, `.env` kept; the branch's new head built, the containers recreated), `stop`, `restart`, `status`, `logs`, `check`, `uninstall` (data kept), `purge` (all data). By hand: `cd docker && cp env.example .env`, fill it in, make `DATA_DIR`'s folders, `docker compose build && docker compose up -d`.

- Containers: `mongo` (8.3, sign-in required; its users from `setup/mongo_users.js`, which `docker.sh` downloads with `docker/`), `app` (PHP-FPM, AlmaLinux 9 + Remi, the installer's packages, the code cloned at build), `daemon`, `web` (nginx: the static files, from the app image, and PHP, plain HTTP on `HTTP_BIND:HTTP_PORT`, `127.0.0.1:8080`); profiles `browser` (`playwright`: the AI steps' web browser, with its own firewall table) and `mailpit` (the outgoing mail, its page on `127.0.0.1:MAILPIT_PORT`, `8025`; off with `--mail=host-haraka`), on by default
- The data is in folders of `DATA_DIR` (setup: `docker-volumes` in the user's home, made with their owners): `config` (`app.env`, `plugins.json`, `mcp.json`; keep a copy of `app.env`: `APP_SECRET`), `logs`, `var`, `tmp`, `bounces`, `mongo-data`, `mailpit`
- The Services page is read-only there: `docker compose restart daemon`; the console: `docker compose exec app app/v <command>`
- Upgrade: `bash docker.sh update`: it updates itself first, then `docker/`, `setup/` and the images. A `docker.sh` from before 0.99.1073 does not: download it again once (the `curl` line above), then `update` (the app adds the new indexes at its start)
- Plugins: those of the app's repository (one per vendor) are in the image and listed in `DATA_DIR/config/plugins.json` at the start, on (`"enabled": false` turns one off). RegionalRO and RegionalEU are in the app's repository since 0.99.1039: `docker.sh update` builds without their old clones, and an older `.env`'s `QFLOWS_PLUGINS` / `NFN_PLUGINS` are no longer read
- A demo account: `bash docker.sh demo [--name=...] [--password=...]` makes Northwind Supplies (no credential, no AI provider): Finance (expense approval, a weekly Excel report by email, onboarding, supplier check), IT Operations (a simulated Wazuh playbook, certificate expiry watch), Romania (an EUR invoice checked by ANAF e-Factura, made into a PDF, never uploaded), EU tenders (TED). All published with past runs, open tasks, filled tables; it prints the account id and the users (sign in as `nw.maria`). Its emails (all to `@northwind.example`) are kept for Mailpit: `http://127.0.0.1:8025`. Supplier check, Romania and EU tenders need their plugins on (ANAF, VIES, BNR, TED; skipped without them). `bash docker.sh demo-delete --account=<id>` deletes it
- Development, in a clone only: `docker.sh setup --code=working-tree` (`compose.dev.yaml`: the working tree mounted over the image's code, the site on `127.0.0.1` only)
- Files: `docker.sh`, the templates shared with the servers in `setup/`, and all the others in `docker/` (`compose*.yaml`, the images and their `Dockerfile.dockerignore`, `env.example`, `.env`); `docker compose` commands run there. More: the docs, Self-hosting > Docker Compose

#### Reverse proxy (HTTPS)

The `web` container trusts `X-Forwarded-For` and `X-Forwarded-Proto` from private addresses (Docker's networks: the host's proxy arrives from the bridge's gateway): the app sees the client's address and HTTPS (secure session cookies). Keep `HTTP_BIND=127.0.0.1` unless the port is reachable only by your proxy. Set `BASE_URL` (or the setup's public address) to the proxy's `https://` address.

nginx on the host, the certificate from certbot (`certbot --nginx -d flows.example.com`, or `certbot certonly` and the paths below):

```nginx
server {
    listen 80;
    server_name flows.example.com;
    return 301 https://$host$request_uri;
}
server {
    listen 443 ssl;
    http2 on;
    server_name flows.example.com;
    ssl_certificate     /etc/letsencrypt/live/flows.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/flows.example.com/privkey.pem;
    add_header Strict-Transport-Security "max-age=31536000" always;

    # uploads (the app's limit), long steps (the app's FastCGI timeout)
    client_max_body_size 100M;
    proxy_read_timeout 600s;
    proxy_send_timeout 600s;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
    }
}
```

On RHEL with SELinux, nginx may connect to the port only after `setsebool -P httpd_can_network_connect 1`. Caddy instead (its own certificate): `flows.example.com { reverse_proxy 127.0.0.1:8080 }`, with `request_body { max_size 100MB }` for large uploads.

#### Inbound mail (your Haraka on the host)

The Email (inbound) trigger needs Haraka with qflows's plugin (`setup/haraka/`): it stores the mail in MongoDB (user `nfn_haraka`) and tells the daemon (`NEWJOB`). The same Haraka relays and DKIM-signs the app's outgoing mail. The DKIM keys, the DNS records and port 25 are yours, so Haraka runs on the host, not in compose.

1. `docker.sh setup --mail=host-haraka`: mailpit off, adds `compose.mail.yaml`, which publishes the database (`MONGO_HOST_PORT`, 27017) and the daemon (`DAEMON_HOST_PORT`, 9000) on the host's `127.0.0.1` for Haraka, and gives the app `host.docker.internal` (`HARAKA_HOST`; the setup's SMTP server, port 25). Start (or `docker compose up -d` again).
2. Haraka (Node.js 20 or later), as root, from a clone of the repository (`git clone https://github.com/serbanconstantinescu/qflows-core.git`, its folder); `.env`'s values: `NFN_HARAKA_PW`, `MONGO_DB`, `MONGO_HOST_PORT`, `DAEMON_HOST_PORT`, `DATA_DIR`:

   ```bash
   R=$PWD H=/opt/qflows-haraka DOMAIN=mail.example.com
   mkdir -p $H && cd $H && npm init -y >/dev/null
   npm install --omit=dev https://github.com/haraka/Haraka/archive/refs/tags/v3.3.4.tar.gz mongodb@^3.5.5
   cp -r $R/setup/haraka/{plugins,config,dkim} .
   for f in aliases connection.ini http.ini log.ini outbound.ini outbound.bounce_message outbound.bounce_message_html \
            outbound.bounce_message_image smtp.ini tls.ini; do cp -n node_modules/haraka/config/$f config/; done
   sed -i "s|@DOMAIN@|$DOMAIN|g; s|@MONGO_DB@|qflows-db|g" config/{nfn.ini,me}
   sed -i '/^daemonize=/d; /^daemon_log_file=/d; /^daemon_pid_file=/d' config/smtp.ini   # in the foreground (systemd)
   ```

   Then in `config/nfn.ini`: `uri=mongodb://nfn_haraka:<NFN_HARAKA_PW>@127.0.0.1:<MONGO_HOST_PORT>/?authSource=<MONGO_DB>`, `job_host=127.0.0.1`, `job_port=<DAEMON_HOST_PORT>`, `bounce_dir=<DATA_DIR>/bounces`.
3. Relaying: the app's mail comes from the containers' addresses, not `127.0.0.1`: add them to `config/relay_acl_allow` (`172.16.0.0/12`, or the subnets of `docker network inspect <COMPOSE_PROJECT_NAME>_backend` and `_browser`). With firewalld, the containers must reach the host's port 25 (Docker's `docker` zone accepts them by default).
4. DKIM: `cd $H/config/dkim && ../../dkim/dkim_key_gen.sh $DOMAIN root`, then publish the TXT record it prints (also in `$DOMAIN/dns`); one key per sender domain. DNS: an MX record of `$DOMAIN` to this host, SPF for the app's sender domains.
5. A unit, `/etc/systemd/system/qflows-haraka.service` (as root: port 25), then `systemctl daemon-reload && systemctl enable --now qflows-haraka`:

   ```ini
   [Unit]
   Description=qflows inbound mail (Haraka)
   After=network-online.target docker.service
   Wants=network-online.target

   [Service]
   ExecStart=/usr/bin/node /opt/qflows-haraka/node_modules/haraka/bin/haraka -c /opt/qflows-haraka
   Restart=on-failure
   RestartSec=5

   [Install]
   WantedBy=multi-user.target
   ```
6. The app: `MAIL_INBOUND_DOMAIN='mail.example.com'` in `DATA_DIR/config/app.env`, then `docker compose restart app daemon`. The Inbound mail tab checks port 25 on `host.docker.internal`.

After an update of the app, copy `setup/haraka/plugins/nfn.js` to `/opt/qflows-haraka/plugins/` again and restart Haraka.

### By hand (other systems)

Install PHP, its extensions, MongoDB, nginx with a PHP-FPM pool running as the app's user, and polkit. Then clone the app into that user's home, with its submodules (the libraries in `app/pkgs`):

```sh
git clone --recurse-submodules https://github.com/serbanconstantinescu/qflows-core.git /home/app
sudo /home/app/install.sh nginx --server-name=flows.example.com
```

Open the site. While there is no `app.env`, every address shows the setup wizard. It checks the prerequisites, then asks for the server settings (public address, MongoDB, outgoing email) and the first account with its owner. After that, install the options and the services with the scripts in `scripts/` (see *The parts* above).

### After installing

- Keep a copy of `app.env` in a safe place. Its `APP_SECRET` encrypts the stored credentials, and they cannot be read without it.
- Check the installation with the check suite: `cd app/commands && ./CheckCommand.sh`.
- Upgrade: back up, run `git pull` and `git submodule update --init`, then create any new indexes with `cd app/commands && ../v sys::indexes`, and restart PHP-FPM and the daemon with `sudo systemctl restart php-fpm qflows-daemon`.
