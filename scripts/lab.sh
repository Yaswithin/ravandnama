#!/usr/bin/env bash
# rn-testlab control script. LAB ONLY. Nothing here talks to any live host or database.
# Subcommands are listed with: scripts/lab.sh help
set -euo pipefail

LAB_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$LAB_DIR"

PROJECT="${RNLAB_PROJECT:-rnlab}"
STACK="${RNLAB_STACK:-main}"          # main (sql_mode empty) | strict (scenario S10)
ZIP_NAME="Ravandnama-0.6.9-review-a3-1.zip"

die() { echo "ERROR: $*" >&2; exit 1; }
info() { echo "== $*"; }

if [ "$STACK" = "strict" ]; then
  DB_SVC=db_strict; APP_SVC=app_strict; LOG_DIR=/lab/log_strict
  APP_URL=http://app_strict:8080
else
  DB_SVC=db; APP_SVC=app; LOG_DIR=/lab/log
  APP_URL=http://app:8080
fi

load_env() {
  [ -f .env ] || die ".env is missing. Run: scripts/lab.sh init-env"
  set -a; . ./.env; set +a
}

dc() {
  if [ "$STACK" = "strict" ]; then
    docker compose -p "$PROJECT" --profile strict "$@"
  else
    docker compose -p "$PROJECT" "$@"
  fi
}

# Run a one-off command in the runner container (lab network only, no dependencies started).
runner() {
  dc --profile tools run --rm --no-deps -T \
    -e "LAB_APP_URL=${APP_URL}" -e "LAB_LOG=${LOG_DIR}/inject.log" \
    -e "DB_DSN=mysql:host=${DB_SVC};dbname=${LAB_DB_NAME};charset=utf8mb4" \
    runner "$@"
}

db_client() {   # reads SQL from stdin; password goes through the environment, not the command line
  dc exec -T -e "MYSQL_PWD=${LAB_DB_PASS}" "$DB_SVC" mariadb --default-character-set=utf8mb4 "$@" -u"${LAB_DB_USER}" "${LAB_DB_NAME}"
}

wait_db() {
  info "waiting for ${DB_SVC} to become healthy"
  for _ in $(seq 1 60); do
    st="$(docker inspect -f '{{.State.Health.Status}}' "$(dc ps -q "$DB_SVC")" 2>/dev/null || true)"
    [ "$st" = "healthy" ] && return 0
    sleep 3
  done
  die "${DB_SVC} did not become healthy"
}

rand_hex() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }

cmd_init_env() {
  [ ! -f .env ] || die ".env already exists; refusing to overwrite it."
  sed -e "s/^LAB_DB_PASS=.*/LAB_DB_PASS=$(rand_hex 16)/" \
      -e "s/^LAB_DB_ROOT_PASS=.*/LAB_DB_ROOT_PASS=$(rand_hex 16)/" \
      -e "s/^LAB_KEY=.*/LAB_KEY=$(rand_hex 24)/" .env.example > .env
  chmod 600 .env
  info ".env created with random lab-only values (not printed)."
}

cmd_prereqs() {
  command -v docker >/dev/null || die "docker not found"
  docker compose version
  command -v unzip >/dev/null || die "unzip not found"
  command -v sha256sum >/dev/null || die "sha256sum not found"
  info "prerequisites present"
}

hash_tree() { ( cd "$1" && find . -type f -print0 | sort -z | xargs -0 sha256sum ); }

cmd_verify_source() {
  local zip="source-zip/${ZIP_NAME}"
  [ -f "$zip" ] || die "Put ${ZIP_NAME} into source-zip/ (it is not shipped inside the lab)."
  local want have
  want="$(tr -d ' \r\n' < EXPECTED_SOURCE_SHA256)"
  have="$(sha256sum "$zip" | cut -d' ' -f1)"
  [ "$want" = "$have" ] || die "ZIP hash mismatch. expected=${want} actual=${have}"
  # A previous run made the copy read-only (chmod a-w); give the owner write access again so that it can be replaced.
  [ ! -d source ] || chmod -R u+w source
  rm -rf source source.tmp
  mkdir source.tmp
  unzip -q "$zip" -d source.tmp
  [ -d source.tmp/Ravandnama-0.6.9 ] || die "unexpected ZIP layout"
  mv source.tmp/Ravandnama-0.6.9 source
  rmdir source.tmp
  [ ! -f source/.env ] || die "source/.env must not exist"
  hash_tree source > evidence/source-hashes-before.txt
  chmod -R a-w source
  info "source extracted and fingerprinted: $(wc -l < evidence/source-hashes-before.txt) files, ZIP hash OK"
}

cmd_source_recheck() {
  [ -f evidence/source-hashes-before.txt ] || die "no 'before' fingerprint; run verify-source first"
  hash_tree source > evidence/source-hashes-after.txt
  if diff -q evidence/source-hashes-before.txt evidence/source-hashes-after.txt >/dev/null; then
    info "PASS: source unchanged (T0e)"
  else
    diff evidence/source-hashes-before.txt evidence/source-hashes-after.txt || true
    die "FAIL: source changed"
  fi
}

cmd_up() {
  load_env
  [ -d source ] || die "source/ missing. Run: scripts/lab.sh verify-source"
  if [ "$STACK" = "strict" ]; then dc up -d --build db_strict app_strict; else dc up -d --build db app; fi
  wait_db
}

cmd_down() { load_env; dc down; }

cmd_destroy() {
  load_env
  [ "${RNLAB_CONFIRM_DESTROY:-}" = "$PROJECT" ] || die "set RNLAB_CONFIRM_DESTROY=${PROJECT} to delete all lab volumes of this project"
  dc down -v
}

cmd_import_schema() {
  load_env
  local s=schema/live-structure.sql m=schema/migrations-data.sql
  [ -f "$s" ] || die "missing ${s} (phpMyAdmin export: structure only, with AUTO_INCREMENT values)"
  [ -f "$m" ] || die "missing ${m} (phpMyAdmin export: DATA of the table 'migrations' only, complete inserts)"
  # The guard and the import must see exactly the same bytes: work on private copies made once.
  local tmp; tmp="$(mktemp -d)"
  # shellcheck disable=SC2064
  trap "rm -rf '${tmp}'" EXIT
  cp "$s" "${tmp}/structure.sql"; cp "$m" "${tmp}/migrations.sql"
  # Cheap text screens first (no SQL is run yet).
  if grep -qE '[A-Za-z0-9._+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}' "${tmp}/structure.sql" "${tmp}/migrations.sql"; then die "an e-mail-like string was found in the schema files"; fi
  if grep -qF '$2y$' "${tmp}/structure.sql" "${tmp}/migrations.sql"; then die "a password-hash-like string was found in the schema files"; fi
  # Default-deny statement guard (lab/sql_guard.php, runs in the runner container; no database needed, the SQL is never printed).
  # Anything it cannot prove valid stops the import. Nothing is imported unless BOTH files are accepted.
  #   structure file : DROP TABLE IF EXISTS / CREATE TABLE / ALTER TABLE ADD|MODIFY|AUTO_INCREMENT only; no data statement at all.
  #   migrations file: ONLY "INSERT INTO migrations (...) VALUES (...)" with exactly the three expected names, plus harmless SET/transaction lines.
  info "checking ${s} with the statement guard (structure mode)"
  runner php /lab/inject/sql_guard.php structure < "${tmp}/structure.sql" || die "${s} refused by the statement guard; nothing was imported"
  info "checking ${m} with the statement guard (migrations mode)"
  runner php /lab/inject/sql_guard.php migrations < "${tmp}/migrations.sql" || die "${m} refused by the statement guard; nothing was imported"
  info "importing structure into the lab database (${DB_SVC})"
  db_client < "${tmp}/structure.sql"
  db_client < "${tmp}/migrations.sql"
  local names
  names="$(echo 'SELECT GROUP_CONCAT(name ORDER BY name SEPARATOR ",") FROM migrations;' | db_client | tail -n 1)"
  [ "$names" = "001_init.sql,002_calendar_feed.sql,schema_doctor_v1" ] || die "migrations table must hold exactly the three live names; found: ${names}"
  info "structure imported; migrations table holds the three expected names"
}

cmd_snapshot() {
  load_env
  local n="${1:?snapshot name}"
  dc exec -T -e "MYSQL_PWD=${LAB_DB_PASS}" "$DB_SVC" mariadb-dump --default-character-set=utf8mb4 --no-tablespaces \
    --add-drop-table --single-transaction -u"${LAB_DB_USER}" "${LAB_DB_NAME}" > "snapshots/${STACK}-${n}.sql"
  info "snapshot saved: snapshots/${STACK}-${n}.sql"
}

cmd_restore() {
  load_env
  local n="${1:?snapshot name}"
  [ -f "snapshots/${STACK}-${n}.sql" ] || die "no snapshot ${STACK}-${n}"
  db_client < "snapshots/${STACK}-${n}.sql"
}

cmd_seed() {
  load_env
  local n="${1:?seed name}"
  [ -f "seeds/${n}.sql" ] || die "no seed ${n}"
  # Only comment lines, blank lines, the single INSERT header for the users table and the synthetic rows are accepted.
  if grep -vE '^(--.*|[[:space:]]*|INSERT INTO `users` \(`id`, `email`, `password_hash`, `created_at`\) VALUES|\([0-9]+, .lab-seed-[0-9]+@lab\.invalid., .LAB-NOT-A-REAL-HASH., .[0-9: -]+.\)[,;])$' "seeds/${n}.sql" | grep -q .; then
    die "seed file has unexpected content"
  fi
  db_client < "seeds/${n}.sql"
}

# Read-only: every base table of the lab database (names taken from the imported schema, never from a fixed list) must hold zero rows,
# except the bookkeeping table `migrations`, which must hold exactly the three expected names. Exact COUNT(*) is used (TABLE_ROWS is only an estimate).
assert_baseline_empty() {
  local tables t sql="" counts nonempty="" name cnt n_tables n_lines names req
  tables="$(echo "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME;" | db_client -N)" \
    || die "could not list the tables of the lab database"
  [ -n "$tables" ] || die "the lab database has no tables; run import-schema first"
  for req in users tokens records login_attempts migrations; do
    printf '%s\n' "$tables" | grep -qx "$req" || die "table ${req} is missing in the lab database; import-schema did not complete"
  done
  n_tables=0
  while IFS= read -r t; do
    [[ "$t" =~ ^[A-Za-z0-9_]+$ ]] || die "a table name has unexpected characters; it cannot be checked safely"
    sql+="SELECT '${t}', COUNT(*) FROM \`${t}\` UNION ALL "
    n_tables=$((n_tables + 1))
  done <<< "$tables"
  sql="${sql% UNION ALL };"
  counts="$(printf '%s\n' "$sql" | db_client -N)" || die "could not count the rows of the lab tables"
  n_lines="$(printf '%s\n' "$counts" | grep -c . || true)"   # grep -c exits 1 on zero lines; that must reach the check below, not abort silently
  [ "$n_lines" = "$n_tables" ] || die "row counts are incomplete (${n_lines} of ${n_tables} tables); refusing to build a baseline"
  while IFS=$'\t' read -r name cnt; do
    [ "$name" = "migrations" ] && continue
    [[ "$cnt" =~ ^[0-9]+$ ]] || die "unreadable row count for table ${name}"
    [ "$cnt" = "0" ] || nonempty+=" ${name}=${cnt}"
  done <<< "$counts"
  [ -z "$nonempty" ] || die "these tables already hold rows:${nonempty}. The 'none' baseline must be empty. Run: RNLAB_CONFIRM_DESTROY=${PROJECT} scripts/lab.sh destroy, then up and import-schema again"
  names="$(echo 'SELECT GROUP_CONCAT(name ORDER BY name SEPARATOR ",") FROM migrations;' | db_client -N)" || die "could not read the migrations table"
  [ "$names" = "001_init.sql,002_calendar_feed.sql,schema_doctor_v1" ] || die "migrations must hold exactly the three expected names; found: ${names}"
  info "baseline check: ${n_tables} tables, all empty except migrations (the three expected names)"
}

cmd_make_baselines() {
  load_env
  assert_baseline_empty          # read-only, and before any snapshot or seed
  cmd_snapshot none
  cmd_seed seed_1_9
  cmd_snapshot seed19
  cmd_restore none
  info "baselines: none (no accounts), seed19 (ids 1..9)"
}

cmd_isolation_check() {
  load_env
  local fail=0
  net="$(docker network ls --filter "name=${PROJECT}_labnet" --format '{{.Name}}' | head -n 1)"
  [ -n "$net" ] || die "lab network not found (is the lab up?)"
  [ "$(docker network inspect -f '{{.Internal}}' "$net")" = "true" ] && echo "PASS network ${net} is internal" || { echo "FAIL network not internal"; fail=1; }
  if dc config 2>/dev/null | grep -qE '^[[:space:]]+ports:'; then echo "FAIL a published port exists"; fail=1; else echo "PASS no published ports"; fi
  for svc in "$APP_SVC" "$DB_SVC"; do
    cid="$(dc ps -q "$svc")"
    if [ -z "$cid" ]; then echo "FAIL ${svc} is not running; cannot verify its routes"; fail=1; continue; fi
    # Pure sh (no awk): a missing tool must never turn into a false PASS. Any failure to read the table is a FAIL.
    if ! routes="$(docker exec "$cid" sh -c 'test -r /proc/net/route && while read -r _ dest _; do [ "$dest" = "00000000" ] && echo DEFAULT; done < /proc/net/route; exit 0')"; then
      echo "FAIL ${svc}: could not read the routing table"; fail=1
    elif ! docker exec "$cid" sh -c 'test -r /proc/net/route' >/dev/null 2>&1; then
      echo "FAIL ${svc}: /proc/net/route not readable"; fail=1
    elif [ -n "$routes" ]; then
      echo "FAIL ${svc} has a default route"; fail=1
    else
      echo "PASS ${svc} has no default route"
    fi
    pb="$(docker inspect -f '{{json .HostConfig.PortBindings}}' "$cid")"
    case "$pb" in "{}"|"null") echo "PASS ${svc} publishes no port" ;; *) echo "FAIL ${svc} has port bindings: ${pb}"; fail=1 ;; esac
  done
  mounts="$(docker inspect -f '{{range .Mounts}}{{.Destination}}={{.RW}} {{end}}' "$(dc ps -q "$APP_SVC")")"
  echo "$mounts" | tr ' ' '\n' | grep -q '^/srv/app=false$' && echo "PASS source mounted read-only" || { echo "FAIL source mount is not read-only (${mounts})"; fail=1; }
  echo "$mounts" | tr ' ' '\n' | grep -q '^/lab/inject=false$' && echo "PASS lab scripts mounted read-only" || { echo "FAIL /lab/inject is not read-only (${mounts})"; fail=1; }
  # the only writable mounts of the app must be the two documented log volumes
  rw="$(echo "$mounts" | tr ' ' '\n' | grep '=true$' | sed 's/=true$//' | sort | tr '\n' ' ')"
  [ "$rw" = "/lab/log /srv/app/storage/logs " ] && echo "PASS writable mounts are only the log volumes" || { echo "FAIL unexpected writable mounts: ${rw}"; fail=1; }
  # the pattern is assembled from pieces so that this script does not match itself
  live_pat='ravandnama''os|aqe''lan|ct\.''ws|infinity''free|epi''zy'
  if grep -rniE "$live_pat" compose.yml .env.example lab scripts seeds docker >/dev/null 2>&1; then
    echo "FAIL a live host name appears in the lab files"; fail=1
  else
    echo "PASS no live host names in lab files"
  fi
  [ "$fail" = 0 ] && info "ISOLATION OK" || die "ISOLATION CHECK FAILED"
}

# p-sqlmode needs rows to observe the PHP type of users.id: it temporarily loads seed19 and ALWAYS returns to the empty baseline.
# The restore runs from an EXIT trap, so it happens after success, after a failing probe (set -e), after die, and after Ctrl-C / SIGTERM.
# The probe's own exit status is never hidden. If the restore itself fails, that is reported loudly and the exit status is non-zero.
P_SQLMODE_DIRTY=0
p_sqlmode_cleanup() {
  local orig=$?
  trap - EXIT INT TERM
  if [ "$P_SQLMODE_DIRTY" = 1 ]; then
    P_SQLMODE_DIRTY=0
    [ "$orig" = 0 ] || echo "p-sqlmode FAILED (exit status ${orig}); restoring the empty baseline anyway" >&2
    if ! ( cmd_restore none ); then
      echo "ERROR: RESTORE OF THE EMPTY BASELINE FAILED. The lab database may still hold seed19 data (or a half-restored state)." >&2
      echo "       Do NOT run scenarios. Run: scripts/lab.sh restore none   (or destroy and rebuild the lab)." >&2
      [ "$orig" != 0 ] || orig=1
    else
      info "empty baseline (none) restored" >&2
    fi
  fi
  exit "$orig"
}

cmd_p_sqlmode() {
  load_env
  # Both baselines must exist BEFORE anything is changed, so that the way back is guaranteed to be possible.
  [ -f "snapshots/${STACK}-seed19.sql" ] && [ -f "snapshots/${STACK}-none.sql" ] || die "baselines missing for stack ${STACK}; run make-baselines first"
  trap p_sqlmode_cleanup EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  P_SQLMODE_DIRTY=1              # from here on the empty baseline must be restored, whatever happens (also if the first restore fails half-way)
  cmd_restore seed19
  runner php /lab/inject/pdo_probe.php "out=pdo_probe-${STACK}"
}
cmd_p_http() { load_env; runner php /lab/inject/scenario.php probe-http "out=probe-http-${STACK}"; }
cmd_t0() { load_env; cmd_restore none; runner php /lab/inject/scenario.php t0 "out=t0-${STACK}"; }

cmd_s1() {
  load_env
  local n="${1:-40}"
  cmd_restore none
  for i in $(seq 1 "$n"); do runner php /lab/inject/scenario.php trial "label=s1-$i" "out=s1-${STACK}"; done
}

cmd_s1b1() {   # independent samples: fresh snapshot (ids 1..9) for every trial
  load_env
  local n="${1:-40}"
  for i in $(seq 1 "$n"); do
    cmd_restore seed19
    runner php /lab/inject/scenario.php trial "label=s1b1-$i" "out=s1b1-${STACK}"
  done
}

cmd_s1b2() {   # sequence: one database, consecutive registrations (reported separately from s1b1)
  load_env
  local n="${1:-40}"
  cmd_restore seed19
  for i in $(seq 1 "$n"); do runner php /lab/inject/scenario.php trial "label=s1b2-$i" "out=s1b2-${STACK}"; done
}

cmd_ctl() {
  load_env
  local name="${1:?scenario name: s2 s3 s4 s5a s5b s6 s7}"
  case "$name" in
    s8) die "s8 is optional and isolated: use: RNLAB_PROJECT=rnlab-s8 RNLAB_CONFIRM_S8=yes scripts/lab.sh s8" ;;
    s3) cmd_restore seed19 ;;
    *)  cmd_restore none ;;
  esac
  local strict=0; [ "$STACK" = "strict" ] && strict=1
  runner php /lab/inject/scenario.php ctl "name=${name}" "strict=${strict}" "out=ctl-${name}-${STACK}"
}

cmd_s10() {
  [ "$STACK" = "strict" ] || die "S10 needs the strict stack: RNLAB_STACK=strict scripts/lab.sh s10"
  for s in s2 s3 s4; do cmd_ctl "$s"; done
}

cmd_s8() {
  [ "${RNLAB_CONFIRM_S8:-}" = "yes" ] || die "S8 is optional and destructive for its own database. Set RNLAB_CONFIRM_S8=yes"
  [ "$PROJECT" != "rnlab" ] || die "run S8 in its own project name, e.g. RNLAB_PROJECT=rnlab-s8"
  [ "$STACK" = "main" ] || die "S8 uses the main stack"
  load_env
  cmd_restore none
  runner php /lab/inject/scenario.php ctl "name=s8" "strict=0" "out=ctl-s8-${PROJECT}"
  runner php /lab/inject/scenario.php trial "label=s8-followup" "out=ctl-s8-${PROJECT}"
  info "S8 done. Now discard its database: RNLAB_PROJECT=${PROJECT} RNLAB_CONFIRM_DESTROY=${PROJECT} scripts/lab.sh destroy"
}

cmd_help() {
  cat <<'H'
init-env | prereqs | verify-source | source-recheck | up | down | destroy
import-schema | snapshot <n> | restore <n> | seed <n> | make-baselines
isolation-check | p-sqlmode | p-http | t0
s1 [N] | s1b1 [N] | s1b2 [N] | ctl <s2|s3|s4|s5a|s5b|s6|s7> | s10 | s8
Environment: RNLAB_PROJECT (default rnlab), RNLAB_STACK (main|strict).
H
}

sub="${1:-help}"; shift || true
case "$sub" in
  init-env) cmd_init_env ;; prereqs) cmd_prereqs ;; verify-source) cmd_verify_source ;; source-recheck) cmd_source_recheck ;;
  up) cmd_up ;; down) cmd_down ;; destroy) cmd_destroy ;;
  import-schema) cmd_import_schema ;; snapshot) cmd_snapshot "$@" ;; restore) cmd_restore "$@" ;; seed) cmd_seed "$@" ;;
  make-baselines) cmd_make_baselines ;; isolation-check) cmd_isolation_check ;;
  p-sqlmode) cmd_p_sqlmode ;; p-http) cmd_p_http ;; t0) cmd_t0 ;;
  s1) cmd_s1 "$@" ;; s1b1) cmd_s1b1 "$@" ;; s1b2) cmd_s1b2 "$@" ;;
  ctl) cmd_ctl "$@" ;; s10) cmd_s10 ;; s8) cmd_s8 ;;
  help|*) cmd_help ;;
esac
