"""Synthetic split configuration shared by offline tests and local rehearsals."""
import base64
from pathlib import Path
import secrets

ROOT = Path(__file__).resolve().parents[2]


def configuration(directory, tag="fixture", port=18480, origin="https://fixture.example.ts.net"):
    directory = Path(directory).resolve()
    directory.mkdir(parents=True, exist_ok=True)
    key = lambda: "base64:" + base64.b64encode(secrets.token_bytes(32)).decode()
    passwords = {name: secrets.token_hex(32) for name in ("mongo_admin", "query", "postgres_admin", "forum", "redis")}
    settings = dict(line.split("=", 1) for line in
                    (ROOT / "scripts/docker/production.env.example").read_text().splitlines()
                    if line and not line.startswith("#"))
    settings.update(RELEASE_TAG=tag, PRODUCTION_ENV_DIR=str(directory),
                    PRODUCTION_HTTP_PORT=str(port), PRODUCTION_URL=origin)
    files = {
        "compose.env": settings,
        "query.env": {
            "APP_KEY": key(), "MONGODB_DATABASE": "moogle",
            "MONGODB_URI": f"mongodb://mifolyo_query:{passwords['query']}@mongo:27017/?authSource=moogle&serverSelectionTimeoutMS=2000&serverSelectionTryOnce=false",
            "REDIS_PASSWORD": passwords["redis"],
        },
        "forum.env": {"APP_KEY": key(), "DB_PASSWORD": passwords["forum"], "MAIL_MAILER": "log",
                      "MAIL_FROM_ADDRESS": "rehearsal@example.invalid"},
        "mongo.env": {"MONGO_INITDB_ROOT_USERNAME": "mifolyo_admin", "MONGO_INITDB_ROOT_PASSWORD": passwords["mongo_admin"],
                      "MONGO_QUERY_USERNAME": "mifolyo_query", "MONGO_QUERY_PASSWORD": passwords["query"]},
        "postgres.env": {"POSTGRES_USER": "postgres", "POSTGRES_DB": "postgres",
                         "POSTGRES_PASSWORD": passwords["postgres_admin"], "FORUM_DB_PASSWORD": passwords["forum"]},
        "redis.env": {"REDIS_PASSWORD": passwords["redis"]},
    }
    for name, values in files.items():
        path = directory / name
        with path.open("x") as stream:
            stream.write("".join(f"{k}={v}\n" for k, v in values.items()))
        path.chmod(0o600)
    directory.chmod(0o700)
    return directory / "compose.env"
