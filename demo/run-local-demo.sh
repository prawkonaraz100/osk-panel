#!/usr/bin/env bash
# Local-only disposable demo of the exact approved RC. Run from WSL2/Linux.
set -Eeuo pipefail
umask 077
RC=d6990d161695204d52bbd92e588dd1494fc31129
HASH=f6af704d65f93c07a73125121721cbbca0da532637128f4552ef94f7b31db52e
TOOLS="$(cd "$(dirname "$0")" && pwd)"
SOURCE="$(git -C "$TOOLS" rev-parse --show-toplevel)"
PACKAGE="$(realpath "$1")"
WORK="$(realpath -m "$2")"
MODE="$3"
[[ "$MODE" = --once || "$MODE" = --keep ]] || { echo "Use: bash demo/run-local-demo.sh <RC.zip or extracted package dir> <new directory> --keep|--once"; exit 2; }
[[ ! -e "$WORK" ]] || { echo "Refusing an existing demo directory"; exit 2; }
for cmd in git php composer node npm docker python3 curl tar setsid; do command -v "$cmd" >/dev/null || { echo "Missing: $cmd"; exit 2; }; done
php -r 'if(PHP_VERSION_ID<80500 || PHP_VERSION_ID>=80600) exit(1); foreach(["pdo_pgsql","redis","mbstring","intl"] as $x) if(!extension_loaded($x)) {fwrite(STDERR,"Missing PHP extension: ".$x.PHP_EOL);exit(1);}'
[[ "$(node -v)" = v24.20.0 ]] || { echo "Use Node 24.20.0 (.nvmrc)"; exit 2; }
git -C "$SOURCE" cat-file -e "$RC^{commit}"
unset DOCKER_HOST DOCKER_CONTEXT
[[ "$(docker context inspect default --format '{{.Endpoints.docker.Host}}')" == unix://* ]] || { echo "Refusing non-local Docker endpoint"; exit 2; }
docker --context default info >/dev/null
python3 - <<'PY'
import socket
for port in (15432,16379,15000,8123,8125,2526):
    with socket.socket() as s:
        try: s.bind(('127.0.0.1',port))
        except OSError: raise SystemExit(f'Local port {port} is busy; stop only your own service or choose another machine.')
PY
mkdir -p "$WORK/runtime" "$WORK/evidence" "$WORK/logs" "$WORK/package"
python3 - "$PACKAGE" "$WORK/package" "$RC" "$HASH" <<'PY'
import sys,pathlib,zipfile,hashlib,json,shutil,tarfile
source,out,sha,digest=sys.argv[1:]
source,out=pathlib.Path(source),pathlib.Path(out)
archive=f'osk-panel-{sha}.tar.gz'
manifest=f'osk-panel-{sha}.manifest.json'
names=[archive,archive+'.sha256',manifest]
if source.is_dir():
    for name in names: shutil.copyfile(source/name,out/name)
else:
    with zipfile.ZipFile(source) as z:
        if z.testzip() is not None: raise SystemExit('ZIP integrity failure')
        if set(z.namelist())!=set(names): raise SystemExit('Unexpected ZIP members')
        for name in names: (out/name).write_bytes(z.read(name))
a=out/archive
actual=hashlib.sha256(a.read_bytes()).hexdigest()
m=json.loads((out/manifest).read_text())
assert actual==digest==(out/(archive+'.sha256')).read_text().split()[0]
assert m==dict(release_sha=sha,artifact=archive,sha256=digest,contains_env_file=False)
with tarfile.open(a) as t:
    for member in t.getmembers():
        p=pathlib.PurePosixPath(member.name)
        assert not p.is_absolute() and '..' not in p.parts
        assert not any(part=='.env' or part.startswith('.env.') for part in p.parts)
print('RC_ARCHIVE_SHA256=PASS '+actual)
PY
# Source files from the exact commit supply only the missing development harness.
git -C "$SOURCE" archive "$RC" | tar -xf - -C "$WORK/runtime"
tar -xzf "$WORK/package/osk-panel-$RC.tar.gz" -C "$WORK/runtime"
cd "$WORK/runtime"
# Use prebuilt frontend from the accepted archive, no replacement npm build.
test -f public/build/manifest.json
cat > "$WORK/compose.demo.yml" <<'YAML'
services:
  postgres:
    ports: !override ["127.0.0.1:15432:5432"]
  redis:
    ports: !override ["127.0.0.1:16379:6379"]
  moto:
    ports: !override ["127.0.0.1:15000:5000"]
YAML
PROJECT="osk-panel-demo-d6990-$(python3 -c 'import secrets;print(secrets.token_hex(4))')"
printf '%s\n' "$PROJECT" > "$WORK/project.txt"
compose() { docker --context default compose -p "$PROJECT" -f "$WORK/runtime/compose.yml" -f "$WORK/compose.demo.yml" "$@"; }
compose config --format json > "$WORK/logs/compose.json"
python3 - "$WORK/logs/compose.json" "$PROJECT" <<'PY'
import json,sys
c=json.load(open(sys.argv[1]))
assert c['name']==sys.argv[2]
for name,port,target in [('postgres','15432',5432),('redis','16379',6379),('moto','15000',5000)]:
    p=c['services'][name]['ports']
    assert len(p)==1 and p[0]['host_ip']=='127.0.0.1' and str(p[0]['published'])==port and p[0]['target']==target
PY
# Never inherit production database, mail, app or provider environment values.
CLEAN=(env -i "PATH=$PATH" "HOME=$HOME" "LANG=C.UTF-8" "OSK_BROWSER_E2E=1" "APP_ENV=local")
clean() { "${CLEAN[@]}" "$@"; }
STARTED=0
APP_PID=
MAIL_PID=
cleanup() {
  set +e
  [[ -z "$APP_PID" ]] || kill -- "-$APP_PID" 2>/dev/null
  [[ -z "$MAIL_PID" ]] || kill -- "-$MAIL_PID" 2>/dev/null
  if [[ "$STARTED" = 1 ]]; then compose down -v; fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM
cp .env.example .env
python3 - <<'PY'
import pathlib,secrets
p=pathlib.Path('.env')
values={
 'APP_ENV':'local','APP_URL':'http://127.0.0.1:8123','APP_DEBUG':'false',
 'DB_HOST':'127.0.0.1','DB_PORT':'15432','DB_DATABASE':'osk_panel',
 'REDIS_HOST':'127.0.0.1','REDIS_PORT':'16379','AWS_ENDPOINT':'http://127.0.0.1:15000',
 'MAIL_MAILER':'smtp','MAIL_SCHEME':'smtp','MAIL_HOST':'127.0.0.1','MAIL_PORT':'2526',
 'MAIL_URL':'smtp://127.0.0.1:2526','MAIL_FROM_ADDRESS':'demo-no-reply@example.test',
 'MAIL_EHLO_DOMAIN':'localhost','PASSWORD_RESET_MAILER':'smtp',
 'PASSWORD_RESET_URL_TEMPLATE':'"http://127.0.0.1:8123/reset-password?token={token}"',
 'SENSITIVE_IDENTIFIER_LOOKUP_KEY':secrets.token_hex(32),
 'INTERNAL_EXAM_STATION_VERIFIER_KEY_V1':secrets.token_hex(32),
 'SAMPLE_DATA_ENABLED':'true','OPS_ALERTING_ENABLED':'false',
 'RETENTION_EXECUTOR_ENABLED':'false','SOCIAL_OAUTH_PROVIDERS_JSON':'[]'
}
lines=[]
for line in p.read_text().splitlines():
    key=line.split('=',1)[0]
    if key in values: lines.append(key+'='+values.pop(key))
    else: lines.append(line)
lines.extend(k+'='+v for k,v in values.items())
p.write_text('\n'.join(lines)+'\n')
PY
clean composer install --no-interaction --prefer-dist --no-progress
clean php artisan key:generate --force
# Composer adds dev-only dependencies for the repository's exact bootstrap.
clean composer check-platform-reqs
STARTED=1
compose up -d --wait
clean php tests/Browser/bootstrap.php | tee "$WORK/logs/bootstrap.log"
grep -q 'BROWSER_E2E_BOOTSTRAP=PASS' "$WORK/logs/bootstrap.log"
# Use exact pinned browser package; install Chromium dependencies beforehand if needed.
(cd tests/Browser && clean npm ci --omit=optional && clean npx --no-install playwright install chromium)
cp "$TOOLS/walkthrough.mjs" tests/Browser/demo-walkthrough.mjs
# Only adapt the existing synthetic recipient in a private local copy of the test mailbox.
sed 's/browser-reset-owner@example.test/browser-student-initial-license@example.test/g' tests/Browser/reset-mailbox.mjs > "$WORK/mailbox.mjs"
setsid "${CLEAN[@]}" node "$WORK/mailbox.mjs" > "$WORK/logs/mailbox.log" 2>&1 & MAIL_PID=$!
setsid "${CLEAN[@]}" php artisan serve --no-reload --host=127.0.0.1 --port=8123 > "$WORK/logs/app.log" 2>&1 & APP_PID=$!
for i in $(seq 1 60); do
  if curl -fsS http://127.0.0.1:8125/health >/dev/null && curl -fsS http://127.0.0.1:8123/login >/dev/null; then break; fi
  sleep 1
done
curl -fsS http://127.0.0.1:8125/health
curl -fsS http://127.0.0.1:8123/login >/dev/null
python3 - <<'PY'
import smtplib
with smtplib.SMTP('127.0.0.1',2526,timeout=5) as s:
    assert s.ehlo()[0]==250
    assert s.mail('demo-no-reply@example.test')[0]==250
    assert s.rcpt('outside@example.invalid')[0]==550
print('LOCAL_SMTP_RECIPIENT_GUARD=PASS')
PY
DEMO_PASSWORD="$(python3 -c 'import secrets;print("Aa1!"+secrets.token_hex(18))')"
printf 'URL: http://127.0.0.1:8123/login\nLogin: browser-student-initial-license@example.test\nHaslo: %s\n' "$DEMO_PASSWORD" > "$WORK/credentials.txt"
"${CLEAN[@]}" "DEMO_PASSWORD=$DEMO_PASSWORD" "DEMO_EVIDENCE=$WORK/evidence" node tests/Browser/demo-walkthrough.mjs
echo "Demo ready. Evidence: $WORK/evidence; credentials: $WORK/credentials.txt"
if [[ "$MODE" = --keep ]]; then
  echo "Open http://127.0.0.1:8123/login in Windows browser. Keep this WSL terminal running. Ctrl+C destroys ONLY this disposable demo project and its volume."
  wait "$APP_PID"
fi
