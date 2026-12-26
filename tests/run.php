<?php

/**
 * 소셜 로그인 모듈 - 테스트 실행 진입점
 *
 *   php modules/sociallogin/tests/run.php               전체
 *   php modules/sociallogin/tests/run.php Unit          단위 테스트만
 *   php modules/sociallogin/tests/run.php Integration   통합 테스트만
 *   php modules/sociallogin/tests/run.php Oidc          파일 이름으로 고르기
 *
 * 종료 코드가 0이고 마지막 줄이 SOCIALLOGIN_RESULT: PASS여야 성공이다.
 */

require_once __DIR__ . '/bootstrap.php';

use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Runner;

echo 'sociallogin 테스트 — PHP ' . PHP_VERSION . ', 라이믹스 ' . RX_VERSION . ', 캐시 ' . (getenv('SL_CACHE') ?: 'off') . "\n\n";

register_shutdown_function([Fixture::class, 'cleanUp']);

$result = Runner::run(__DIR__ . '/cases', $argv[1] ?? '');

echo "\nSOCIALLOGIN_RESULT: " . ($result === 0 ? 'PASS' : 'FAIL') . "\n";
exit($result);
