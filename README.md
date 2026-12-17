# Brewless CLI

The command line client of [Brewless](https://brewless.eu). It signs this
machine in to your organisation, connects a project to an application and
deploys it to your own cloud account.

## Installation

The client needs PHP 8.4 or newer and `git`. Install it with Composer, for
every project on this machine or in one project:

```bash
composer global require brewless/cli
```

```bash
composer require --dev brewless/cli
```

Installed globally the command is `brewless`, as long as Composer's global
`vendor/bin` directory is on your `PATH`. Installed in a project it is
`vendor/bin/brewless`:

```bash
vendor/bin/brewless list
```

The package holds one built file and requires nothing but PHP, so it does not
touch the versions of your application's own dependencies.

### Staying up to date

Once a day, before a command, the client looks whether a newer version was
released. If so it says which and asks whether to upgrade first. Yes installs
it the way the client was installed (Composer, or the downloaded file after
its checksum matched) and then runs what you asked for with the new version;
no shows the command to do it later and carries on. It only asks a person
at a terminal: in a pipeline or a pipe it stays silent, and
`BREWLESS_NO_UPDATE_CHECK=1` turns it off.

### Without Composer

Every release carries the same file, with a checksum next to it:

```bash
curl -fsSL -o brewless https://github.com/brewless/cli/releases/latest/download/brewless
curl -fsSL https://github.com/brewless/cli/releases/latest/download/brewless.sha256 | shasum -a 256 -c
chmod +x brewless && sudo mv brewless /usr/local/bin/brewless
```

## Usage

```bash
brewless login acme          # sign in; you approve it in the console
brewless init                # connects this project, adds its environments and sets them up
brewless provision production # sets one environment up later, or again after something stopped it
brewless deploy production   # build the current commit and put it live
brewless releases production # what was deployed
brewless rollback production # put the previous release back
brewless cancel production   # stop the release that is under way
brewless command production "migrate:status" # run one console command and show what it prints
brewless tinker production "App\\Models\\User::count()" # run a line of PHP with tinker
brewless wakes production    # what reached the web container over the last day, and how often each container woke
brewless service:push production gliner # build a service of brewless.yml with Docker and put it live
brewless edge:rotate-secret production # replace the secret the edge proves itself with
brewless edge:rotate-origin-token production # replace the token that lets the edge in to a private container
brewless export production   # everything Brewless knows, as a folder with Terraform
brewless detach production   # Brewless stops managing it; it keeps running
```

### A line of PHP

`tinker` runs PHP in an environment's own container, on the live release,
next to its database, and prints what tinker prints: the value of the last
expression, or the exception. It ends with tinker's exit code, 1 when the code
threw. On production it shows the code and asks first; `--force` skips that.

```bash
brewless tinker staging "App\\Models\\User::where('email', 'ada@example.com')->first()?->name"
brewless tinker production "config('queue.default')"
```

It has the same 50 seconds as `command`; longer work belongs in a queued job.
Brewless passes the code on and keeps neither it nor the output: the audit
trail says that tinker ran, not what. It needs `brewless/laravel` 1.11 or
later in the application, and `laravel/tinker` in its `require`. A Laravel for Rust
application has no tinker: `brewless command` runs its own console commands.

### The edge secret

With that secret the edge proves to your containers that a request came
through it; without it they believe neither the hostname of the visitor nor
their address. Brewless makes it when it sets an environment up and you never
see it, so there is usually no reason to touch it.

```bash
brewless edge:rotate-secret production
```

Replace it if it may have been seen by someone else. It lives on two sides
that cannot change at the same moment — a rule at the edge and a variable on
your containers — so your containers hold the new secret and the one before
it until the edge has moved over. That takes two releases, which put the image
that is live now live again: nothing is built, nothing is rolled back, and
your site keeps answering throughout. Each of those releases empties the edge
cache, as every release does.

It needs `brewless/laravel` 1.2 or later in the application; an older version
holds one secret at a time, and the command says so instead of replacing it.

A private web container (`edge.private_origin: true`) lets the edge in with a
token of its own, which you can replace the same way:

```bash
brewless edge:rotate-origin-token production
```

The new token is tried on the container before the edge sends it, and the old
one is deleted only after, so your site keeps answering. No release is needed:
the edge adds the token, the container does not hold it.

### Files from another S3 bucket

`storage:import` copies the files of a bucket at AWS, or at any other S3
service, into the bucket of an environment. It never removes anything, and a
file that is there already is left alone, so running it again copies only what
is new. By default rclone does the copy in a job of your own Scaleway project;
`--local` copies through this machine instead.

```bash
brewless storage:import production --from-env=../old-app/.env       # the AWS_* lines of the old application
SOURCE_AWS_ACCESS_KEY_ID=… SOURCE_AWS_SECRET_ACCESS_KEY=… \
  brewless storage:import production s3://my-bucket/uploads --source-region=eu-west-1
brewless storage:import production s3://my-bucket --source-profile=migration --dry-run
brewless storage:status production                                   # how far the last copy got
```

See https://docs.brewless.eu/applications/moving-files.

### Another database

`db:import` copies a PostgreSQL or MySQL database, or a dump `pg_dump` wrote,
into the database of an environment; MySQL into PostgreSQL is converted on the
way with pgloader. It changes nothing at the source and refuses a destination
that holds tables, unless you pass `--replace`. By default the copy runs in a
job of your own Scaleway project; `--local` runs the same script in Docker on
this machine, and a copy from a file always does.

```bash
SOURCE_DB_PASSWORD=… brewless db:import test mysql://brewless-import@shop-db.example.eu/vapor
brewless db:import production --from-env=../old-app/.env --dry-run   # the DB_* lines of the old application
brewless db:import test --file=~/dumps/shop.sql                       # a dump on this machine (also .sql.gz, -Fc, -Ft)
brewless db:import-status production                                  # how far the last copy got
```

See https://docs.brewless.eu/applications/moving-a-database.

### Database capacity

A Serverless SQL Database scales between the vCPU bounds you gave it. For a
sale, a launch or a nightly import you can raise them for a while with a
boost, now or planned ahead (Business plan and up). A large raise can restart
the database, closing its connections for up to about two minutes, so a
planned boost warms up first (15 minutes by default) and cools down after (30).
Before it is sent you see what Scaleway is likely to bill for it and are asked
to confirm; `--yes` skips the question in a pipeline, and `--key` makes a step
that can run twice without boosting twice.

```bash
brewless db:capacity production                             # the bounds, what Scaleway gives now, and the boosts
brewless db:boost production --min=4 --max=15 --for=2h      # from now; waits until Scaleway gives 4 vCPU (--no-wait returns at once)
brewless db:boost production --min=4 --max=15 --at="2027-05-01 10:00" --until=12:00 --name="Spring sale"
brewless db:boost:extend production spring-sale --until=14:00   # end later
brewless db:boost:cancel production spring-sale                # a planned one is cancelled, a running one ends and cools down
```

`--at` is read in the time zone of this machine (`TZ`), unless you give an
offset: `--at=2027-05-01T10:00:00+02:00`.

### DNS

The records of a zone at Bunny DNS that Brewless manages for one of your
environments can be read and changed from here too. The ids come from
`dns:list`; removing asks first unless you pass `--force`.

```bash
brewless dns:list                                    # the zones Brewless manages
brewless dns:list example.eu                         # the records of one zone, with their ids
brewless dns:add example.eu a www 203.0.113.7        # add a record; @ is the domain itself
brewless dns:add example.eu mx @ mx.example.eu --priority=10
brewless dns:update example.eu 1234 --value=203.0.113.8 # change what you give, keep the rest
brewless dns:remove example.eu 1234                  # remove a record (asks first; --force to skip)
```

### Mail records

The DNS records the domain an environment sends mail from needs, at
Transactional Email or at Lettermint, with their whole value and whether the
mailer found them. `--check` has the mailer look them up now, and Brewless
asks it again every quarter of an hour for two hours, until it found them all.

```bash
brewless mail:records production            # every record, in full
brewless mail:records production --check    # have the mailer look now
```

### Backups

Backups by Brewless run in your own cloud account: a runner in your Scaleway
project copies your databases, buckets and configuration with restic into a
bucket in another region, and to any second place you add. Brewless sees
names, sizes and times; the data and the recovery key never pass through it.

```bash
brewless backup:switch on                       # backups on for the application's production environments (off: switch off)
brewless backup:status production              # last run, protection, schedule, items, destinations
brewless db:adopt production <instance id> --database=shop --all-databases   # a Managed Database you made yourself
brewless backup:list production                # recovery points, newest first
brewless backup:run production --wait          # back up now and follow it
brewless backup:restore production --database=shop-production --point=59ee   # into a new database
brewless backup:restore production --bucket=shop-files --path=invoices/       # some files, into a new bucket
brewless backup:download production --database=shop-production               # a .sql.zst from your own bucket
brewless backup:kit production                 # the Recovery Kit as a zip: restore without Brewless
brewless backup:recovery-key production        # a new recovery key, shown once, here
brewless backup:test production --wait         # restore the newest backup into temporary databases, check it, remove them
```

A restore goes into a new database or bucket, from the newest recovery point
unless `--point` names one. `--to=<the database itself>` overwrites it: you
type its name twice (once to ask, once to start), or give it once to
`--force=<name>`. Files can also go back into their own bucket, under a
folder of their own: `--to=<the bucket> --path=... --prefix=restored`.

`backup:test` asks Brewless for a restore test now: the newest backup is
loaded into temporary databases in your own Scaleway account, checked
(tables, row counts, extensions, a sample of every bucket read back) and
removed again. Brewless refuses it when it would cost more than your policy
allows, and while a restore runs. `--wait` follows it and shows every check;
the command fails unless the restore was checked. Needs Brewless with
restore tests.

The recovery key is made by the runner and encrypted with a key pair this
machine makes for the occasion; Brewless only passes the ciphertext on. When
the runner offers it, that is a post-quantum hybrid: HPKE with ML-KEM-768 and
X25519 (X-Wing); an older runner gets RSA-OAEP. You
are asked a few of its characters back before it counts as stored.

A second destination for every environment (bunny.net, Hetzner, Backblaze B2
or any S3 service) is added from here. Its access key and secret key are
asked without echo, or read from `BREWLESS_BACKUP_ACCESS_KEY` and
`BREWLESS_BACKUP_SECRET_KEY`. As from the console, Brewless writes them into
the Secret Manager of every environment that backs up and keeps no copy.

```bash
brewless backup:destination:add bunny-de --kind=bunny --bucket=acme-backups
brewless backup:destination:add hetzner --endpoint=https://fsn1.your-objectstorage.com --region=fsn1 --bucket=acme --object-lock
brewless backup:destination:test bunny-de      # write, read, list, delete, versioning, Object Lock
brewless backup:destination:list
```

## What init asks

`brewless init` writes `brewless.yml` (no secrets) and then asks what the
application should have:

1. which environments, `production` and `staging` unless you say otherwise,
   and in which region;
2. for each one: a new Serverless SQL Database, a database that stands in
   your Scaleway project already, or none;
3. where its jobs wait: in that database, in a queue at Scaleway Queues, or
   nowhere;
4. whether it gets a private bucket for its files.

The framework is read from the project: `laravel` or `symfony` from its
`composer.json`, `laravel-rust` ([Laravel for Rust](https://laravel.com/rust/docs))
from a `Cargo.toml` that depends on `laravel-rust`, and `generic` otherwise.
`--framework=` overrules it.

With several Scaleway projects connected, a new application is first asked
which one it runs in (`--project=` names it by name or ID).

It says back what that comes to and makes it, in your own accounts, after one
yes. Say no and it prints the `brewless provision` line that does the same
later.

A script names everything and is asked nothing:

```bash
brewless init --application=shop --environments=production,staging --region=fr-par \
    --database=new --queue=sqs --bucket --mail=scaleway --edge-cache=1h --yes --no-interaction
```

A new production environment is asked for its mailer: Scaleway Transactional
Email (`--mail=scaleway`, the default), Lettermint with your own account
(`--mail=lettermint`), or none (`--mail=none`, which keeps the `MAIL_MAILER` of
your application). The answer goes into `brewless.yml` as `mail`.

A Laravel application is asked how long the edge (bunny.net) may keep its
public pages: an hour (the default), a day, or not at all. The answer goes into
`brewless.yml` as `edge.cache` for every new environment. Every deploy empties
the edge, so an hour or a day only matters between deploys. `--edge-cache=1h`,
`1d`, `30m`, a number of seconds or `0` says it without a question; a script
that says nothing gets an hour. Only pages that are the same for every visitor
are kept (no session, no cookie, nobody signed in); `brewless/laravel` 0.18
and up lets a page that needs no session go without, and `init` says so when
the project has an older one. A Laravel for Rust application is asked the same;
its crate `brewless-laravel` reads the same setting, and `init` says how to
register it when `src/app.rs` does not yet.

### Disaster recovery

Not switched on in Brewless yet. `dr:plan` shows what rebuilding an
environment in another region from its backups would take, and changes
nothing: the recovery point it starts from (the newest outside the region
you leave), where each resource lands (outside Paris a Serverless SQL
Database becomes Managed PostgreSQL DB-DEV-S; in Milan the crons run on an
Instance), whether the point holds the source of the release so the rebuild
does not need your Git provider, an estimate at list prices, the steps, and
what cannot be done.

```bash
brewless dr:plan production --region=nl-ams
brewless dr:plan production --region=pl-waw --json
```

`dr:run` does the rebuild. It makes a new environment next to the old one,
`<environment>-<region>` (`production-nl-ams`), sets it up in your own
Scaleway project with backups of its own, puts the databases and buckets of
the recovery point back from the old environment's backups, and deploys the
commit of the point when the point holds its source. It asks first, says
what it costs a month at list prices, and follows the rebuild step by step;
`--no-wait` only starts it. The old environment, its domains and the CDN stay
as they are: pointing them at the new environment is a step of its own, and
not doing it is the way back. Variables are not in the backups unless the
policy says so: when the old environment had variables the new one lacks,
nothing is deployed, and `dr:run` names them. Push them with `env:push`,
then deploy the commit of the point with `dr:deploy`. `dr:status`, given
either environment, says how the rebuild stands: the names still missing,
the release, and whether the domains are switched.

```bash
brewless dr:run production --region=nl-ams
brewless dr:run production --region=pl-waw --point=59ee2b10 --no-wait
brewless dr:status production
brewless env:push production-nl-ams
brewless dr:deploy production-nl-ams
```

`dr:switch` points the domains at the rebuild, once a release of it is live.
The edge in front of the old environment, with every domain on it, then
sends its visitors to the new one; the DNS records stay as they are. The old
environment keeps running with an edge address of its own, and nothing is
removed. You type the name of the rebuilt environment to approve it.
`--check` has Brewless ask its home page once first and stop on a server
error; without it Brewless sends it nothing, so it can keep sleeping.
Domains that point at the container itself rather than the edge stay with
the old environment.

```bash
brewless dr:switch production-nl-ams --check
```

### Coming from Laravel Vapor

With a `vapor.yml` in the project, `init` offers to start from it
(`--from-vapor` starts from it without asking). It writes a `brewless.yml` with
every setting Brewless has a key for: the PHP version, memory and timeouts of
the web, release and worker containers, warm containers and concurrency as
replicas, the queues, the scheduler, build steps Brewless does not run already,
deploy hooks as release commands, and per environment its database, queue,
bucket and domains. What it cannot carry over is printed once, with what to do
instead. Nothing at Vapor or AWS is read or changed. Your variables, the data
in your databases and the files in your buckets are yours to move; `init` lists
them at the end. `brewless plan` shows the file next to what stands.

## PHP version

A release is built for the PHP version your `brewless.yml` names:

```yaml
php: "8.6"
```

Brewless builds for PHP 8.3, 8.4, 8.5 and 8.6. `brewless init` writes the line
for a new application: the newest version Brewless builds that your project
takes, read from the `php` requirement in your `composer.json` and in the
packages of your `composer.lock`. It says so when a package holds it back, and
`--php=` overrules it. An application that exists already gets no line from
`init`, so it stays on the version it is built for.

A Laravel for Rust application (`framework: laravel-rust`) has no PHP version:
`init` writes no line for it and refuses `--php`, and `deploy` asks for none.

Without the line Brewless builds for its default version, 8.4. The versions it
can build are listed when you ask for one it cannot.

## What happens on a deploy

0. What `brewless.yml` asks of the environment's resources is done first:
   an environment it names that does not exist yet is made and set up, an
   environment that runs gets the database, queue or bucket it is missing,
   and the domains it does not answer on yet are added after a yes (or with
   `--domains`), since a domain can move visitors. The DNS records the mail
   domain still needs are written after a yes too (or with `--mail-records`)
   when Brewless manages its zone, and named otherwise. What stands is never
   switched for something else; that is refused with its line, and nothing is
   deployed.
1. The current commit is packed (`git archive`): only what is committed is deployed.
2. The archive is uploaded straight into a private bucket of **your own**
   Scaleway project, through a link that works for fifteen minutes. The source
   does not pass through Brewless.
3. A job in your project builds the image and pushes it to your registry. When
   the build fails, the client prints the last lines of its log under the error,
   with anything secret left out.
4. The release commands (migrations) run on the new image. If they fail,
   nothing changes for visitors.
5. The web container switches to the new image and has to answer healthy,
   then the workers follow.

The client prints each step as it finishes and ends with the address of the
environment. In a terminal, the step that is still running gets a live line
with its seconds and what it waits for; in a log (no terminal, or with
`--no-interaction`) only the finished steps are printed.

## Services

A service is a program next to your application that is not PHP, such as a
model, in a container of its own. Name it in `brewless.yml` with the directory
of its Dockerfile:

```yaml
environments:
  production:
    services:
      gliner:
        build: services/gliner
        memory: 4096
        min: 0
        max: 5
        concurrency: 2
```

Besides `memory`, `cpu` and `timeout`, a service takes its scaling:

| Key | Default | What it does |
| --- | --- | --- |
| `min` | `0` | The fewest replicas that keep running; `0` lets the service sleep when nobody calls it, `1` keeps one warm. |
| `max` | `1` | The most replicas Scaleway starts (up to 50). |
| `concurrency` | Scaleway's own, 50 | How many requests one replica takes at once before Scaleway starts another (1 to 80). Without it Brewless sends none and the container keeps what it has. |

A service with two worker processes per replica takes `concurrency: 2`: with
`max: 5`, ten requests then run side by side on five replicas instead of
waiting on one. The settings take effect at the next `service:push`, also when
the image did not change; a deploy of the application does not change them.
`brewless plan` shows them next to what the container has, marked as applied
by `brewless service:push`. `concurrency` needs Brewless with service scaling.

`brewless service:push production gliner` builds that Dockerfile with Docker
on this machine (for `linux/amd64`), uploads the image straight into a private
bucket of your own Scaleway project, and Brewless puts it in your project's
registry and runs it. The image is never public and does not pass through
Brewless. The container gets a secret in `SERVICE_TOKEN`; the next deploy gives
your application `GLINER_URL` and the same secret in `GLINER_TOKEN`. This needs
Docker, and Brewless with services (BL-139).

## Signing in

`brewless login` shows a code and a link. Approving it in the console gives
this machine a token of its own, kept in `~/.config/brewless/credentials.json`
(readable by you only). The token acts as you, works for 30 days and can be
ended from the Account page of the console at any time.

### In a pipeline

A pipeline does not sign in. Make a pipeline token under **Pipeline tokens**
on the Account page of the console and give it to the pipeline as the secret
`BREWLESS_API_TOKEN`. With that variable set, the client uses it instead of
the sign-in of the machine; the organisation comes from `brewless.yml`. The
token acts as the person who made it, with their rights, and works until it
is revoked or that person leaves the organisation.

```bash
composer global require brewless/cli
BREWLESS_API_TOKEN=bl_… brewless deploy production --no-interaction
```

With `--no-interaction` the client asks nothing, and it ends with a non-zero
exit code when the deploy fails, so the pipeline fails with it.

When Deploy on push already releases each push, a pipeline can follow that
release instead of starting a second one. `--follow` waits for the release of
the commit (15 minutes at most, `--wait` in seconds changes that), follows it
and ends non-zero when it does not go live:

```bash
BREWLESS_API_TOKEN=bl_… brewless releases production --follow="$GITHUB_SHA"
```

## Brewless MCP

Brewless MCP lets an AI client read your organisation and, when you allow it,
change it. Each organisation has its own server at
`https://<organisation>.brewless.eu/mcp`, and each gets its own entry in a
client, named `brewless-<organisation>`. The client signs in to each
organisation itself, in a browser window; the Brewless client never handles
that sign-in and writes no token, header or secret anywhere. New connections
are read-only until you allow more in Brewless.

```bash
brewless mcp:install --client=claude --organisation=acme   # add acme's server to Claude Code
brewless mcp:install --organisation=acme --organisation=globex # several organisations, clients picked from a list
brewless mcp:status          # per organisation: which clients have it, and whether its server answers
brewless mcp:doctor          # per organisation: what is wrong, with a fix
brewless mcp:disconnect --organisation=acme # remove acme's entry from your clients
```

`mcp:install` uses the client's own command when it is on your `PATH`
(`claude`, `codex`, `code`, `gemini`, `vibe`) and shows it before running it.
Otherwise it changes the client's settings file: it shows the change as a
diff, asks, changes only the Brewless entry and keeps the rest of the file as
it was. `--scope=project` writes the file of this project instead of your own
(`.mcp.json`, `.cursor/mcp.json`, `.vscode/mcp.json`, …), which is safe to
commit: it holds only the URL. `--print` shows the commands and settings and
changes nothing; `--yes` skips the questions.

| Client | `--client` | How | Settings file |
| --- | --- | --- | --- |
| Claude Code | `claude` | `claude mcp add` | `~/.claude.json`, `.mcp.json` |
| Codex | `codex` | `codex mcp add`, or printed to paste | `~/.codex/config.toml` |
| Cursor | `cursor` | settings file | `~/.cursor/mcp.json`, `.cursor/mcp.json` |
| VS Code | `vscode` | `code --add-mcp` | its user `mcp.json`, `.vscode/mcp.json` |
| Gemini CLI | `gemini` | `gemini mcp add` | `~/.gemini/settings.json`, `.gemini/settings.json` |
| Zed | `zed` | settings file | `~/.config/zed/settings.json`, `.zed/settings.json` |
| Windsurf | `windsurf` | settings file | `~/.codeium/windsurf/mcp_config.json` |
| Mistral Vibe | `vibe` | `vibe mcp add` | none |
| Claude Desktop and claude.ai, ChatGPT, Le Chat | `claude-desktop`, `chatgpt`, `le-chat` | the steps to follow in the app | none |

`mcp:disconnect` removes the entry from your clients only. The connection
itself stays in Brewless until you revoke it in that organisation's console,
under Account, MCP connections; the command prints the address. `mcp:status
--json` prints the status as JSON, keyed by organisation, with no token or
e-mail address in it.

## Settings

| Variable | Meaning | Default |
| --- | --- | --- |
| `BREWLESS_HOST` | The domain organisations live under | `brewless.eu` |
| `BREWLESS_SCHEME` | `http` only for a local installation | `https` |
| `BREWLESS_HOME` | Where sign-ins are kept | `~/.config/brewless` |
| `BREWLESS_API_TOKEN` | A pipeline token, used instead of the sign-in of the machine | not set |
| `BREWLESS_NO_UPDATE_CHECK` | `1` never looks for a newer client | not set |

## Development

```bash
composer install
./vendor/bin/pest
./vendor/bin/pint
```

### Releasing

`builds/brewless` is committed: it is the file Composer installs. Build it
with the new version, commit it, then tag.

```bash
php -d phar.readonly=0 brewless app:build brewless --build-version=1.2.3
git commit -am "chore: release 1.2.3" && git tag v1.2.3 && git push origin main v1.2.3
```

## Licence

MIT. See [LICENSE](LICENSE).
