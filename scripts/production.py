#!/usr/bin/env python3
"""Managed application releases for the deployed, split-configuration topology."""
import argparse
import base64
from contextlib import contextmanager
from datetime import datetime, timezone
import fcntl
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tarfile
import tempfile
from urllib.parse import parse_qs, unquote, urlparse

ROOT = Path(__file__).resolve().parents[1]
COMPOSE = ROOT / "scripts/docker/production.compose.yml"
STORES = ("mongo", "postgres", "redis")
APPS = ("query-engine", "forum-engine")
ASSETS = ("query-assets", "forum-assets")
SERVICES = set(STORES + APPS + ASSETS + ("gateway",))
PAYLOADS = ("mongo.archive.gz", "forum.dump", "redis.rdb", "config.private.tar.gz")


class ReleaseError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise ReleaseError(message)


def sha256(path):
    with Path(path).open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def write_json(path, value):
    with Path(path).open("x") as stream:
        json.dump(value, stream, indent=2)
        stream.write("\n")


def validate(config, project):
    services = config["services"]
    require(set(services) == SERVICES, "Unexpected production service set.")
    query, forum = (services[name]["environment"] for name in APPS)
    for name, env in (("query", query), ("forum", forum)):
        key = env.get("APP_KEY", "")
        try:
            decoded = base64.b64decode(key.removeprefix("base64:"), validate=True)
        except (ValueError, TypeError):
            decoded = b""
        require(key.startswith("base64:") and len(decoded) == 32 and len(set(decoded)) >= 8,
                f"{name} APP_KEY must contain a random 32-byte Laravel key.")
        require(env.get("APP_ENV") == "production" and env.get("APP_DEBUG") == "false",
                f"{name} must use production configuration.")
        require(env.get("SESSION_SECURE_COOKIE") == "true", f"{name} requires Secure cookies.")
        require(env.get("QUEUE_CONNECTION") == "sync", f"{name} must retain synchronous jobs.")
        require(not env.get("DB_URL") and not env.get("REDIS_URL"),
                f"{name} must not override the validated datastore target with a URL.")
    require(query["APP_KEY"] != forum["APP_KEY"], "Applications need separate keys.")
    require(query.get("SESSION_DRIVER") == "redis" and query.get("SESSION_ENCRYPT") == "true",
            "Query sessions must remain encrypted in Redis.")
    require(forum.get("DB_HOST") == "postgres" and forum.get("DB_DATABASE") == "mifolyo_forum"
            and forum.get("DB_USERNAME") == "mifolyo", "Unexpected Forum database contract.")
    require(query.get("MONGODB_DATABASE") == "moogle", "Query must retain the moogle database.")
    uri = urlparse(query.get("MONGODB_URI", ""))
    require(uri.scheme == "mongodb" and uri.hostname == "mongo" and bool(uri.username and uri.password),
            "Query requires an authenticated local MongoDB URI.")
    auth_source = parse_qs(uri.query).get("authSource")
    require(auth_source in (["moogle"], ["admin"]),
            "Query must authenticate with its existing local MongoDB account.")
    require(query.get("REDIS_PASSWORD") and forum.get("DB_PASSWORD"), "Datastore credentials are required.")
    mongo, postgres, redis = (services[name]["environment"] for name in STORES)
    for env, names in ((mongo, ("MONGO_INITDB_ROOT_USERNAME", "MONGO_INITDB_ROOT_PASSWORD")),
                       (postgres, ("POSTGRES_PASSWORD", "FORUM_DB_PASSWORD")),
                       (redis, ("REDIS_PASSWORD",))):
        require(all(env.get(name) and "REPLACE" not in env[name] for name in names),
                "Datastore configuration contains missing/placeholder credentials.")
    require(postgres.get("POSTGRES_USER") == "postgres" and postgres.get("POSTGRES_DB") == "postgres",
            "PostgreSQL must retain its separate postgres administrator.")
    require(forum["DB_PASSWORD"] == postgres["FORUM_DB_PASSWORD"], "Forum password differs from its initializer.")
    require(query["REDIS_PASSWORD"] == redis["REDIS_PASSWORD"], "Redis passwords differ.")
    require(re.fullmatch(r"[^\s\"'\\#]+", redis["REDIS_PASSWORD"]),
            "Redis password contains characters unsupported by the retained redis.conf writer.")
    require(unquote(uri.username) != mongo["MONGO_INITDB_ROOT_USERNAME"],
            "Query must not use the MongoDB administrator.")
    if mongo.get("MONGO_QUERY_PASSWORD"):
        require(unquote(uri.username) == mongo.get("MONGO_QUERY_USERNAME", "mifolyo_query")
                and unquote(uri.password) == mongo["MONGO_QUERY_PASSWORD"]
                and auth_source == [mongo.get("MONGO_QUERY_AUTH_DB", "moogle")],
                "Query MongoDB credentials differ from the fresh-volume initializer.")
    require(query.get("FORUM_API_BASE_URL") == "http://gateway:8080"
            and forum.get("SEARCH_API_BASE_URL") == "http://gateway", "Unexpected internal API origin.")
    origin = query["APP_URL"]
    url = urlparse(origin)
    rehearsal = project.startswith("mifolyo-production-rehearsal-")
    allowed_host = (url.hostname or "").endswith(".ts.net")
    if rehearsal:
        allowed_host = allowed_host or (url.hostname or "").endswith(".localhost")
    require(url.scheme == "https" and allowed_host and not url.username and not url.password
            and url.path in ("", "/") and not url.query and not url.fragment
            and (rehearsal or url.port is None), "Use the private HTTPS origin (or an isolated rehearsal origin).")
    require(forum["APP_URL"] == origin and forum["SEARCH_UI_URL"] == origin, "Application origins differ.")
    ports = services["gateway"].get("ports", [])
    require(len(ports) == 1 and ports[0]["host_ip"] == "127.0.0.1"
            and int(ports[0]["target"]) == 80 and 1 <= int(ports[0]["published"]) <= 65535,
            "Gateway must publish one loopback HTTP port.")
    for name, service in services.items():
        require(name == "gateway" or not service.get("ports"), "Only gateway may publish a port.")
        require(service.get("platform") == "linux/amd64", "The first release targets linux/amd64.")
        image = service["image"]
        if name in STORES + ("gateway",):
            require(re.fullmatch(r"[^\s@]+@sha256:[a-f0-9]{64}", image), f"{name} needs a pinned digest.")
        else:
            tag = image.rsplit("/", 1)[-1].partition(":")[2]
            require("@sha256:" in image or (tag and tag != "latest" and "REPLACE" not in tag),
                    f"{name} needs a release-specific image.")
    for role in ("query", "forum"):
        require(services[role + "-engine"]["image"] == services[role + "-assets"]["image"],
                f"{role} app/asset images differ.")
    for name in ("app", "database", "index"):
        require(config["networks"][name].get("internal"), f"{name} network must be private.")
    for name, volume in config["volumes"].items():
        require(not volume.get("external") and volume["name"] == project + "_" + name,
                "Volumes must belong to the selected project.")
    return {"origin": origin.rstrip("/"), "port": int(ports[0]["published"]), "platform": "linux/amd64"}


class Production:
    def __init__(self, env_file, project):
        require(re.fullmatch(r"mifolyo-production(?:-[a-z0-9-]+)?", project), "Invalid production project.")
        self.project, self.env_file = project, Path(env_file).expanduser().resolve()
        require(self.env_file.is_file(), "The selected Compose environment file is missing.")
        require(not any(os.environ.get(k) for k in ("COMPOSE_FILE", "COMPOSE_PROJECT_NAME", "COMPOSE_PROFILES")),
                "Unset ambient COMPOSE_FILE, COMPOSE_PROJECT_NAME and COMPOSE_PROFILES; select the target explicitly.")
        variables = set(re.findall(r"\$\{([A-Z_]+)", COMPOSE.read_text()))
        self.environment = {k: v for k, v in os.environ.items()
                            if not k.startswith("COMPOSE_") and k not in variables}
        self.override = None
        version = self.run(["docker", "compose", "version", "--short"], quiet=True).strip()
        match = re.match(r"v?(\d+)\.(\d+)", version)
        require(match and tuple(map(int, match.groups())) >= (2, 30), "Docker Compose 2.30+ is required.")
        # Resolved secrets stay in memory; configuration failures are not echoed.
        self.config = json.loads(self.compose("config", "--format", "json", quiet=True))
        self.settings = validate(self.config, project)
        unresolved = json.loads(self.compose("config", "--format", "json", "--no-env-resolution", quiet=True))
        self.env_dir = Path(unresolved["services"]["query-engine"]["env_file"][0]["path"]).parent
        for service, name in (("query-engine", "query"), ("forum-engine", "forum"), *[(s, s) for s in STORES]):
            files = unresolved["services"][service]["env_file"]
            require(len(files) == 1 and Path(files[0]["path"]) == self.env_dir / (name + ".env")
                    and files[0].get("format") == "raw", "Expected one external raw environment file per service.")
        paths = [self.env_file, COMPOSE, *[self.env_dir / (s + ".env") for s in ("query", "forum", *STORES)]]
        self.input_hashes = {path: sha256(path) for path in paths}

    def run(self, argv, quiet=False, **kwargs):
        if quiet:
            kwargs.update(stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        result = subprocess.run(argv, env=self.environment, **kwargs)
        require(result.returncode == 0, f"{argv[0]} failed with exit status {result.returncode}.")
        return result.stdout.decode() if quiet else None

    def compose(self, *args, **kwargs):
        require(all(sha256(path) == digest for path, digest in getattr(self, "input_hashes", {}).items()),
                "Deployment configuration changed during the command; rerun preflight.")
        argv = ["docker", "compose", "--project-name", self.project, "--env-file", str(self.env_file),
                "--file", str(COMPOSE)]
        if self.override:
            argv += ["--file", self.override]
        return self.run(argv + list(args), **kwargs)

    def state(self, service):
        ids = self.compose("ps", "--all", "--quiet", service, quiet=True).split()
        require(len(ids) <= 1, f"Expected at most one {service} container.")
        if not ids:
            return None
        return json.loads(self.run(["docker", "inspect", "--format",
            '{"image":{{json .Image}},"state":{{json .State}}}', ids[0]], quiet=True))

    def image_ids(self):
        images, inspected = {}, {}
        for service, model in self.config["services"].items():
            reference = model["image"]
            if reference not in inspected:
                value = json.loads(self.run(["docker", "image", "inspect", reference], quiet=True))[0]
                require(value["Os"] == "linux" and value["Architecture"] == "amd64",
                        f"{service} image is not linux/amd64.")
                inspected[reference] = value["Id"]
            images[service] = inspected[reference]
        return images

    @contextmanager
    def frozen(self, images):
        require(set(images) == SERVICES and all(re.fullmatch(r"sha256:[a-f0-9]{64}", value)
                                                for value in images.values()), "Invalid release image map.")
        for role in ("query", "forum"):
            require(images[role + "-engine"] == images[role + "-assets"], "Release app/asset identities differ.")
        # Complete image resolution precedes maintenance, including rollback images.
        for image in set(images.values()):
            value = json.loads(self.run(["docker", "image", "inspect", image], quiet=True))[0]
            require(value["Id"] == image and value["Architecture"] == "amd64", "Release image identity changed.")
        for service in STORES:
            current = self.state(service)
            require(not current or current["image"] == images[service],
                    f"{service} image change needs a separate datastore migration.")
        self.application_contract(images)
        with tempfile.NamedTemporaryFile(mode="w", suffix=".json") as stream:
            json.dump({"services": {name: {"image": image, "pull_policy": "never"}
                                    for name, image in images.items()}}, stream)
            stream.flush()
            self.override = stream.name
            try:
                yield
            finally:
                self.override = None

    def application_contract(self, images):
        revisions, topics = [], []
        for service in APPS:
            revision = self.run(["docker", "image", "inspect", "--format",
                '{{index .Config.Labels "org.opencontainers.image.revision"}}', images[service]], quiet=True).strip()
            require(re.fullmatch(r"[a-f0-9]{40}", revision), f"{service} has no exact source revision.")
            revisions.append(revision)
            topics.append(self.run(["docker", "run", "--rm", "--network", "none", "--platform", "linux/amd64",
                "--entrypoint", "php", images[service], "-r",
                "echo json_encode(is_file('config/topics.php') ? require 'config/topics.php' : []);"], quiet=True))
        require(revisions[0] == revisions[1], "Application source revisions differ.")
        require(topics[0] == topics[1], "Application topic contracts differ.")

    def stop_app(self):
        self.compose("stop", "gateway", *APPS)

    def start_stores(self):
        self.compose("up", "-d", "--no-build", "--pull", "never", "--no-recreate",
                     "--wait", "--wait-timeout", "180", *STORES)

    def php(self, service, body):
        prefix = "<?php\nrequire '/var/www/vendor/autoload.php';\n$app = require '/var/www/bootstrap/app.php';\n"
        prefix += "$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();\n"
        self.compose("exec", "-T", service, "php", input=(prefix + body).encode())

    def forum_ready(self):
        self.php("forum-engine", """
$m = $app->make('migrator');
if (array_diff(array_keys($m->getMigrationFiles(database_path('migrations'))), $m->getRepository()->getRan())) {
    throw new RuntimeException('Forum migrations are pending.');
}
$topics = array_keys(config('topics', []));
if (App\\Models\\Community::whereIn('slug', $topics)->count() !== count($topics)) {
    throw new RuntimeException('Launch topics are missing.');
}
$response = $app->make(Illuminate\\Contracts\\Http\\Kernel::class)
    ->handle(Illuminate\\Http\\Request::create('/api/health/ready'));
if ($response->getStatusCode() !== 200) { throw new RuntimeException('Forum API is not ready.'); }
echo "Forum schema, topics and API ready.\\n";
""")

    def refresh_apps(self):
        self.compose("up", "-d", "--no-build", "--pull", "never", "--no-deps", "--force-recreate", *ASSETS)
        for service in ASSETS:
            ids = self.compose("ps", "--all", "--quiet", service, quiet=True).split()
            require(len(ids) == 1, f"Expected one {service} job.")
            code = self.run(["docker", "wait", ids[0]], quiet=True).strip()
            require(code == "0", f"{service} failed with exit status {code}.")
        self.compose("up", "-d", "--no-build", "--pull", "never", "--no-deps", "--force-recreate",
                     "--wait", "--wait-timeout", "180", "forum-engine")
        self.forum_ready()
        self.compose("up", "-d", "--no-build", "--pull", "never", "--no-deps", "--force-recreate",
                     "--wait", "--wait-timeout", "180", "query-engine", "gateway")
        self.check()

    def deploy(self, rollback=None):
        images = rollback["images"] if rollback else self.image_ids()
        if rollback:
            require(rollback["project"] == self.project and rollback["settings"] == self.settings,
                    "Rollback manifest belongs to another deployment.")
        with self.frozen(images):
            self.stop_app()
            try:
                self.start_stores()
                if not rollback:
                    self.compose("run", "--rm", "--no-deps", "--pull", "never", "--entrypoint", "php",
                                 "forum-engine", "artisan", "migrate", "--force", "--no-interaction")
                    self.compose("run", "--rm", "--no-deps", "--pull", "never", "--entrypoint", "php",
                                 "forum-engine", "artisan", "db:seed", "--class=TopicCommunitySeeder",
                                 "--force", "--no-interaction")
                self.refresh_apps()
                result = self.manifest()
                require(result["images"] == images, "Running images differ from the frozen release.")
                return result
            except (ReleaseError, OSError, ValueError, KeyError):
                self.stop_app()
                raise

    def check(self):
        states = {service: self.state(service) for service in SERVICES}
        for service in STORES + APPS + ("gateway",):
            require(states[service] and states[service]["state"]["Running"], f"{service} is not running.")
            require(states[service]["state"].get("Health", {}).get("Status") == "healthy",
                    f"{service} container is not healthy.")
        for role in ("query", "forum"):
            asset = states[role + "-assets"]
            require(asset and not asset["state"]["Running"] and asset["state"]["ExitCode"] == 0,
                    f"{role} asset job has not succeeded.")
            require(asset["image"] == states[role + "-engine"]["image"], f"{role} asset image mismatch.")
            app_hash = self.compose("exec", "-T", role + "-engine", "sha256sum",
                                    "/var/www/public/build/manifest.json", quiet=True).split()[0]
            web_hash = self.compose("exec", "-T", "gateway", "sha256sum",
                                    f"/srv/{role}/build/manifest.json", quiet=True).split()[0]
            require(app_hash == web_hash, f"{role} asset manifest mismatch.")
        self.forum_ready()
        self.php("query-engine", """
$ping = (string) Illuminate\\Support\\Facades\\Redis::connection()->ping();
if (ltrim(strtoupper($ping), '+') !== 'PONG') { throw new RuntimeException('Redis is not ready.'); }
$response = $app->make(Illuminate\\Contracts\\Http\\Kernel::class)
    ->handle(Illuminate\\Http\\Request::create('/api/health/ready'));
if ($response->getStatusCode() !== 200) { throw new RuntimeException('Query API is not ready.'); }
echo "Query/MongoDB and Redis ready.\\n";
""")
        for path in ("/api/health/ready", "/api/stats"):
            self.run(["curl", "--fail", "--silent", "--show-error", "--connect-timeout", "5", "--max-time", "20",
                      f"http://127.0.0.1:{self.settings['port']}{path}"], quiet=True)
        self.compose("exec", "-T", "gateway", "wget", "-q", "-O", "/dev/null",
                     "http://127.0.0.1:8080/api/health/ready")
        print("Application readiness and image/asset checks passed.")

    def manifest(self):
        images = {}
        for service in SERVICES:
            state = self.state(service)
            require(state, f"Missing {service} container for release manifest.")
            images[service] = state["image"]
        revisions = {}
        for service in APPS:
            revisions[service] = self.run(["docker", "image", "inspect", "--format",
                '{{index .Config.Labels "org.opencontainers.image.revision"}}', images[service]], quiet=True).strip()
        return {"created_at": datetime.now(timezone.utc).isoformat(), "project": self.project,
                "settings": self.settings, "images": images, "compose_sha256": sha256(COMPOSE),
                "application_revisions": revisions,
                "operator_sources": {str(path.relative_to(ROOT)): sha256(path) for path in
                    (ROOT / "scripts/production.py", ROOT / "scripts/production.sh",
                     ROOT / "scripts/docker/php-production.Dockerfile",
                     ROOT / "scripts/docker/production-mongo-init.js",
                     ROOT / "scripts/docker/production-postgres-init.sh")},
                "caddy_sha256": sha256(ROOT / "scripts/docker/production.Caddyfile")}

    def mongo_tool(self, tool):
        # A JSON object is valid YAML; no password is interpolated into shell arguments.
        return """umask 077; export cfg=$(mktemp); trap 'rm -f "$cfg"' EXIT
mongosh --nodb --quiet --eval 'require("fs").writeFileSync(process.env.cfg, JSON.stringify({password:process.env.MONGO_INITDB_ROOT_PASSWORD}))'
""" + tool + ' --config "$cfg" --username "$MONGO_INITDB_ROOT_USERNAME" --authenticationDatabase admin'

    def backup(self, directory, quiesced):
        directory = Path(directory).expanduser().resolve()
        directory.mkdir(parents=True, exist_ok=True)
        with (directory / ".backup.lock").open("a") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if quiesced:
                require(all(not (self.state(s) or {}).get("state", {}).get("Running")
                            for s in APPS + ("gateway",)), "Stop application writers before a quiesced backup.")
            target = directory / datetime.now(timezone.utc).strftime("production-%Y%m%dT%H%M%S%fZ")
            target.mkdir(mode=0o700)
            commands = [
                ("mongo.archive.gz", ("exec", "-T", "mongo", "sh", "-ec",
                    self.mongo_tool("mongodump --db moogle --archive --gzip"))),
                ("forum.dump", ("exec", "-T", "postgres", "pg_dump", "-U", "postgres",
                                "-d", "mifolyo_forum", "--format=custom")),
                ("redis.rdb", ("exec", "-T", "redis", "sh", "-ec", """
export REDISCLI_AUTH="$REDIS_PASSWORD"; file=$(mktemp /tmp/mifolyo-backup.XXXXXX)
trap 'rm -f "$file"' EXIT
redis-cli --rdb "$file" >&2; redis-check-rdb "$file" >&2; cat "$file"
""")),
            ]
            for name, args in commands:
                partial = target / (name + ".partial")
                with partial.open("xb") as output, (target / (name + ".log")).open("xb") as log:
                    self.compose(*args, stdout=output, stderr=log)
                if name == "mongo.archive.gz":
                    with gzip.open(partial, "rb") as stream:
                        while stream.read(1024 * 1024):
                            pass
                elif name == "forum.dump":
                    with partial.open("rb") as stream, (target / "forum.list").open("xb") as listing:
                        self.compose("exec", "-T", "postgres", "pg_restore", "--list", stdin=stream, stdout=listing)
                partial.rename(target / name)
            with tarfile.open(target / "config.private.tar.gz", "w:gz") as archive:
                for path in sorted(self.env_dir.rglob("*")):
                    require(not path.is_symlink(), "Configuration backups require regular files/directories.")
                    if path.is_file():
                        archive.add(path, arcname="configuration/" + str(path.relative_to(self.env_dir)), recursive=False)
                archive.add(self.env_file, arcname="selected-compose.env", recursive=False)
            record = self.manifest()
            record.update(consistency="quiesced-application" if quiesced else "online-store-level",
                          payloads={name: sha256(target / name) for name in PAYLOADS})
            write_json(target / "manifest.json", record)
            (target / "SHA256SUMS").write_text("".join(
                sha256(target / name) + "  " + name + "\n" for name in PAYLOADS + ("manifest.json",)))
            (target / "COMPLETE").write_text(sha256(target / "SHA256SUMS") + "\n")
            print(f"Backup complete: {target}")
            return target

    def restore(self, source):
        source = Path(source).resolve()
        require((source / "COMPLETE").read_text().strip() == sha256(source / "SHA256SUMS"),
                "Backup completion/checksum index mismatch.")
        rows = {}
        for line in (source / "SHA256SUMS").read_text().splitlines():
            checksum, name = line.split("  ", 1)
            require(name in PAYLOADS + ("manifest.json",) and name not in rows, "Invalid checksum inventory.")
            rows[name] = checksum
        require(set(rows) == set(PAYLOADS + ("manifest.json",)), "Incomplete backup inventory.")
        require(all(sha256(source / name) == value for name, value in rows.items()), "Backup checksum mismatch.")
        backup = json.loads((source / "manifest.json").read_text())
        require(backup["payloads"] == {name: rows[name] for name in PAYLOADS}, "Backup payload manifest mismatch.")
        # Restore only into genuinely unused project storage; never drop existing databases or volumes.
        require(self.project != backup["project"], "Use a new project for independent restoration.")
        require(not self.compose("ps", "--all", "--quiet", quiet=True).strip(), "Restore project already has containers.")
        volumes = self.run(["docker", "volume", "ls", "--format", "{{.Name}}"], quiet=True).splitlines()
        require(not any(v["name"] in volumes for v in self.config["volumes"].values()),
                "Restore project already has volumes.")
        with tarfile.open(source / "config.private.tar.gz", "r:gz") as archive:
            members = archive.getmembers()
            require(all(m.isfile() and not Path(m.name).is_absolute() and ".." not in Path(m.name).parts
                        for m in members), "Invalid configuration archive.")
            require(len({m.name for m in members}) == len(members), "Duplicate configuration archive paths.")
            for name in ("query", "forum", *STORES):
                data = archive.extractfile("configuration/" + name + ".env").read()
                require(data == (self.env_dir / (name + ".env")).read_bytes(),
                        f"Restore {name} configuration must match the backup; preserve credentials and keys.")
        images = self.image_ids()
        require(all(images[s] == backup["images"][s] for s in STORES), "Restore must use the captured datastore images.")
        with self.frozen(images):
            self.start_stores()
            with (source / "mongo.archive.gz").open("rb") as stream:
                self.compose("exec", "-T", "mongo", "sh", "-ec",
                             self.mongo_tool("mongorestore --archive --gzip --nsInclude 'moogle.*'"), stdin=stream)
            with (source / "forum.dump").open("rb") as stream:
                self.compose("exec", "-T", "postgres", "pg_restore", "--exit-on-error", "--no-owner",
                             "--role=mifolyo", "-U", "postgres", "-d", "mifolyo_forum", stdin=stream)
            self.compose("stop", "redis")
            # Redis with AOF enabled ignores an RDB alone. Load it in an isolated
            # one-shot, generate an AOF, then start the normal authenticated server.
            with (source / "redis.rdb").open("rb") as stream:
                self.compose("run", "--rm", "--no-deps", "--pull", "never", "--entrypoint", "sh", "-T", "redis", "-ec",
                             """rm -rf /data/appendonlydir
cat > /data/dump.rdb
redis-check-rdb /data/dump.rdb
redis-server --dir /data --appendonly no --save '' --daemonize yes --bind 127.0.0.1 --logfile /tmp/restore.log
trap 'redis-cli shutdown nosave >/dev/null 2>&1 || true' EXIT
for attempt in $(seq 1 60); do
    if redis-cli ping >/dev/null 2>&1; then break; fi
    sleep 1
done
if ! redis-cli ping >/dev/null 2>&1; then
    cat /tmp/restore.log >&2
    exit 1
fi
redis-cli config set appendonly yes
for attempt in $(seq 1 60); do
    info=$(redis-cli info persistence | tr -d '\\r')
    if printf '%s\\n' "$info" | grep -qx 'aof_rewrite_in_progress:0' &&
       printf '%s\\n' "$info" | grep -qx 'aof_last_bgrewrite_status:ok' &&
       test -f /data/appendonlydir/appendonly.aof.manifest; then
        redis-cli shutdown nosave
        chown -R redis:redis /data
        exit 0
    fi
    sleep 1
done
cat /tmp/restore.log >&2
exit 1""", stdin=stream)
            self.start_stores()
        print("Backup restored into independent stores. Use up to migrate/seed/start the selected application.")


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--env-file", default=os.environ.get("MIFOLYO_PRODUCTION_ENV_FILE",
                        str(Path.home() / "mifolyo-production/config-20261108/compose.env")))
    parser.add_argument("--project", default="mifolyo-production")
    commands = parser.add_subparsers(dest="command", required=True)
    for command in ("config", "build", "check", "check-public", "stop", "stop-app", "status"):
        commands.add_parser(command)
    for command in ("up", "manifest"):
        commands.add_parser(command).add_argument("--receipt")
    rollback = commands.add_parser("rollback")
    rollback.add_argument("manifest")
    rollback.add_argument("--receipt")
    backup = commands.add_parser("backup")
    backup.add_argument("--directory", default=os.environ.get("MIFOLYO_PRODUCTION_BACKUP_DIR",
                        str(Path.home() / "mifolyo-production/backups")))
    backup.add_argument("--quiesced", action="store_true")
    commands.add_parser("restore").add_argument("directory")
    commands.add_parser("logs").add_argument("service", choices=sorted(SERVICES), nargs="?")
    # Also accept target flags after a command (including the backup wrapper).
    for command_parser in commands.choices.values():
        command_parser.add_argument("--env-file", default=argparse.SUPPRESS)
        command_parser.add_argument("--project", default=argparse.SUPPRESS)
    args = parser.parse_args()
    if getattr(args, "receipt", None):
        require(not Path(args.receipt).exists() and Path(args.receipt).parent.is_dir(),
                "Receipt must be a new file in an existing directory.")
    # Serialize maintenance, restore and backup for this operator/project.
    lock = None
    if args.command in ("build", "up", "rollback", "backup", "restore", "stop", "stop-app"):
        require(re.fullmatch(r"mifolyo-production(?:-[a-z0-9-]+)?", args.project), "Invalid production project.")
        lock = open(Path(tempfile.gettempdir()) / (args.project + ".operator.lock"), "a")
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    app = Production(args.env_file, args.project)
    result = None
    if args.command == "config":
        print(json.dumps({"project": app.project, **app.settings}))
    elif args.command == "build":
        require(not subprocess.check_output(["git", "-C", str(ROOT), "status", "--porcelain"]),
                "Commit the candidate before building source-bound images.")
        revision = subprocess.check_output(["git", "-C", str(ROOT), "rev-parse", "HEAD"], text=True).strip()
        app.compose("build", "--build-arg", "SOURCE_REVISION=" + revision, *APPS)
    elif args.command == "up":
        result = app.deploy()
    elif args.command == "rollback":
        result = app.deploy(json.loads(Path(args.manifest).read_text()))
    elif args.command == "manifest":
        result = app.manifest()
    elif args.command in ("check", "check-public"):
        app.check()
        if args.command == "check-public":
            app.run(["curl", "--fail", "--silent", "--show-error", "--connect-timeout", "5", "--max-time", "20",
                     app.settings["origin"] + "/api/health/ready"], quiet=True)
    elif args.command == "stop-app":
        app.stop_app()
    elif args.command == "stop":
        app.compose("stop")
    elif args.command == "status":
        app.compose("ps", "--all")
    elif args.command == "logs":
        app.compose("logs", "--tail=100", *([args.service] if args.service else []))
    elif args.command == "backup":
        app.backup(args.directory, args.quiesced)
    elif args.command == "restore":
        app.restore(args.directory)
    if result:
        if args.receipt:
            write_json(args.receipt, result)
        else:
            print(json.dumps(result, indent=2))


if __name__ == "__main__":
    try:
        main()
    except (ReleaseError, OSError, ValueError, KeyError, tarfile.TarError) as error:
        # Errors from resolved configuration never include the configuration values.
        message = str(error) if isinstance(error, ReleaseError) else type(error).__name__
        sys.exit("Production command failed: " + message)
