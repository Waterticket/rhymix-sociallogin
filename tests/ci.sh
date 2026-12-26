#!/usr/bin/env bash
#
# 소셜 로그인 모듈 - CI 진입점
#
# 빈 라이믹스 사본에서 정적 검사 → 라이믹스 설치 → 모듈 설치 → 테스트까지 실행한다.
#
#   SL_DB_HOST=127.0.0.1 SL_DB_USER=root SL_DB_PASS=root SL_DB_NAME=rhymix_test \
#   bash modules/sociallogin/tests/ci.sh
#
# 실패한 CI가 성공으로 보이지 않도록 단계마다 실제로 실행되었는지 확인하고, 아니면 종료 코드 1로 끝낸다.

set -Eeuo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
MODULE_DIR="modules/sociallogin"

fail() {
	echo
	echo "❌ 실패: $*"
	exit 1
}
trap 'fail "예상하지 못한 오류로 중단했습니다 (ci.sh:${LINENO})"' ERR

echo "== 환경 =="
command -v php > /dev/null || fail "php 실행 파일을 찾을 수 없습니다."
php -v | head -1
[ -f "common/autoload.php" ] || fail "라이믹스 루트가 아닙니다: ${PWD}"
[ -f "${MODULE_DIR}/conf/info.xml" ] || fail "${MODULE_DIR} 가 없습니다. 라이믹스의 modules/ 아래에 모듈을 두었는지 확인하세요."

# 확장이 없으면 나중에 원인을 알기 어려운 오류가 나므로 먼저 확인한다.
for ext in pdo_mysql mbstring simplexml json curl gd openssl; do
	# grep -q는 찾자마자 끝나 php가 SIGPIPE로 종료되고, pipefail 때문에 확장이 없는 것으로 처리된다.
	php -m | grep -ix "${ext}" > /dev/null || fail "PHP 확장 ${ext} 가 없습니다."
done
echo

echo "== 정적 검사 =="
COUNT=0
while IFS= read -r -d '' file; do
	php -l "${file}" > /dev/null || fail "PHP 문법 오류: ${file}"
	COUNT=$((COUNT + 1))
done < <(find "${MODULE_DIR}" -name '*.php' -not -name '*.blade.php' -not -path '*/vendor/*' -print0)
[ "${COUNT}" -gt 0 ] || fail "검사할 PHP 파일이 없습니다."
echo "  PHP 문법 OK (${COUNT}개)"

COUNT=0
while IFS= read -r -d '' file; do
	php -r 'exit(@simplexml_load_file($argv[1]) ? 0 : 1);' "${file}" || fail "XML 오류: ${file}"
	COUNT=$((COUNT + 1))
done < <(find "${MODULE_DIR}" -name '*.xml' -not -path '*/vendor/*' -print0)
[ "${COUNT}" -gt 0 ] || fail "검사할 XML 파일이 없습니다."
echo "  XML OK (${COUNT}개)"
echo

echo "== 테스트 =="
# 코어의 예외 처리기는 오류가 나도 종료 코드 0으로 끝낼 수 있으므로, 끝까지 실행했다는 표시도 확인한다.
LOG="$(mktemp)"
trap 'rm -f "${LOG}"' EXIT
RC=0
php "${MODULE_DIR}/tests/run.php" "$@" 2>&1 | tee "${LOG}" || RC=$?
[ "$(tail -n 1 "${LOG}")" = "SOCIALLOGIN_RESULT: PASS" ] || fail "테스트가 실패했거나 끝까지 실행되지 않았습니다 (종료 코드 ${RC})."
[ "${RC}" -eq 0 ] || fail "테스트가 종료 코드 ${RC} 로 끝났습니다."

echo
echo "✅ 모든 단계 통과"
