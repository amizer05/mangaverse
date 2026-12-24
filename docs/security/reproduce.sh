#!/usr/bin/env bash
# Reproduces T4-T8 and T14 against a LOCAL copy and stores the raw output.
# Usage: bash docs/security/reproduce.sh before|after   (needs php and curl on PATH)
set -u
cd "$(dirname "$0")/../.."
BASE=http://127.0.0.1:8000
OUT="docs/security/evidence/$1"
JAR=$(mktemp)
mkdir -p "$OUT"
trap 'rm -f "$JAR"' EXIT

php artisan cache:clear >/dev/null   # start every run with empty rate limiters

RUN=$(date +%s)
EMAIL="evidence$RUN@example.test"
NAME="evidence$RUN"
PW="Test-$RUN-pass"
json() { php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(explode(".",$argv[1]) as $k) $d=$d[$k]??null; echo is_scalar($d)?$d:json_encode($d);' "$1"; }
api() { curl -s -H 'Accept: application/json' "$@"; }
code() { curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$@"; }
csrf() { curl -s -b "$JAR" -c "$JAR" "$BASE/$1" | grep -o 'name="_token" value="[^"]*"' | head -1 | cut -d'"' -f4; }

REG=$(api -X POST "$BASE/api/v1/register" -d "name=Evidence User" -d "username=$NAME" -d "email=$EMAIL" \
  -d "password=$PW" -d "password_confirmation=$PW" -d "birthday=1999-04-12")
TOKEN=$(echo "$REG" | json token)
[ -n "$TOKEN" ] || { echo "Registration failed: $REG"; exit 1; }

{
  echo "T5 - does an API token survive a password change?"
  echo "GET /api/v1/user with token, before change : HTTP $(code -H "Authorization: Bearer $TOKEN" "$BASE/api/v1/user")"
  echo "PUT /api/v1/user/password                  : HTTP $(code -X PUT -H "Authorization: Bearer $TOKEN" "$BASE/api/v1/user/password" \
    -d "current_password=$PW" -d "password=${PW}2" -d "password_confirmation=${PW}2")"
  echo "GET /api/v1/user with the SAME token       : HTTP $(code -H "Authorization: Bearer $TOKEN" "$BASE/api/v1/user")"
  echo "config sanctum.expiration (minutes)        : $(php artisan tinker --execute 'echo json_encode(config("sanctum.expiration"));')"
} | tee "$OUT/T5.txt"

{
  echo "T6 - private fields visible to others"
  echo "GET /api/v1/users/$NAME without login:"
  api "$BASE/api/v1/users/$NAME"
  echo
} | tee "$OUT/T6.txt"

{
  echo "T14 - new, unverified web account opens /dashboard"
  T=$(csrf register)
  echo "POST /register  : HTTP $(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -c "$JAR" "$BASE/register" --data-urlencode "_token=$T" \
    -d "name=Web User" -d "username=web$RUN" -d "email=web$RUN@example.test" -d "password=$PW" -d "password_confirmation=$PW")"
  echo "GET  /dashboard : $(curl -s -o /dev/null -w 'HTTP %{http_code} %{redirect_url}' -b "$JAR" -c "$JAR" "$BASE/dashboard")"
} | tee "$OUT/T14.txt"

LINES_BEFORE=$(cat storage/logs/*.log 2>/dev/null | wc -l)
{
  echo "T4 - 40 wrong passwords for one account on POST /api/v1/login (count, status)"
  for _ in $(seq 40); do code -X POST "$BASE/api/v1/login" -d "email=$EMAIL" -d "password=wrong"; echo; done | sort | uniq -c
} | tee "$OUT/T4.txt"
LINES_AFTER=$(cat storage/logs/*.log 2>/dev/null | wc -l)

{
  echo "T7 - 5000-character message on POST /api/v1/contact"
  BIG=$(printf 'A%.0s' $(seq 5000))
  echo "HTTP $(code -X POST "$BASE/api/v1/contact" -d "name=Test" -d "email=$EMAIL" -d "subject=Test" -d "message=$BIG")"
  echo "15 normal posts on the same route (count, status)"
  for _ in $(seq 15); do code -X POST "$BASE/api/v1/contact" -d "name=Test" -d "email=$EMAIL" -d "subject=Test" -d "message=Hello from the test"; echo; done | sort | uniq -c
  echo "GET /api/v1/news?per_page=100000 -> meta.per_page = $(api "$BASE/api/v1/news?per_page=100000" | json meta.per_page)"
} | tee "$OUT/T7.txt"

{
  echo "T8 - traces of this run's 40 failed logins for $EMAIL"
  echo "Log files: $(cd storage/logs && ls *.log 2>/dev/null | tr '\n' ' ')"
  echo "Log lines written during the 40 failed logins: $((LINES_AFTER - LINES_BEFORE))"
  grep -hE "$EMAIL|auth\.|user\.|admin\." storage/logs/security*.log 2>/dev/null | tail -8
} | tee "$OUT/T8.txt"
