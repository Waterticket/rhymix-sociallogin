<?php

/**
 * 소셜 로그인 모듈 - 테스트 부트스트랩
 *
 * 빈 라이믹스 사본에 무인 설치한 뒤 Context::init()과 sociallogin 설치까지 끝낸 상태로 돌려준다.
 *
 * 테스트는 모듈 설정과 회원 설정을 바꾸고 회원 테이블을 비우므로, 이 파일이 직접 설치한 사이트에서만 실행한다.
 * 이미 설치된 사이트에서는 아무것도 하지 않고 종료 코드 1로 끝낸다.
 */

if (PHP_SAPI !== 'cli')
{
	exit(1);
}

/** 원인을 남기고 종료 코드 1로 끝낸다. */
function slAbort(string $message): never
{
	fwrite(STDERR, $message . "\n");
	exit(1);
}

/**
 * 오토로더를 읽고 Context를 띄운다.
 *
 * 라이믹스 기본 예외 처리기는 예외를 기록하고 종료 코드 0으로 끝내므로(common/framework/Debug.php),
 * 부트스트랩이 죽어도 성공으로 보이지 않도록 오토로더가 등록한 처리기를 덮어쓴다.
 */
function slBootContext(string $base_dir): void
{
	require_once $base_dir . 'common/autoload.php';

	set_exception_handler(function (\Throwable $e) {
		slAbort(sprintf("\n처리되지 않은 예외\n  %s: %s\n  at %s:%d\n%s", get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()));
	});

	Context::init();
}

/** 빈 라이믹스 사본에 무인 설치한다. */
function slInstallRhymix(string $base_dir, string $marker): void
{
	$db = [];
	foreach (['HOST' => '127.0.0.1', 'PORT' => '3306', 'USER' => 'root', 'PASS' => '', 'NAME' => 'rhymix_test', 'PREFIX' => 'rx_'] as $name => $default)
	{
		$db[$name] = getenv('SL_DB_' . $name) ?: $default;
	}

	// 다른 사이트의 DB를 잘못 지정했을 때 덮어쓰지 않도록, 테이블이 하나도 없는 DB만 사용한다.
	$pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s', $db['HOST'], $db['PORT'], $db['NAME']), $db['USER'], $db['PASS']);
	if ($pdo->query('SHOW TABLES')->fetch())
	{
		slAbort("DB {$db['NAME']} 가 비어 있지 않습니다. 빈 DB를 지정하세요.");
	}
	echo "{$db['HOST']}:{$db['PORT']}/{$db['NAME']} 에 라이믹스를 설치합니다.\n";

	if (!is_dir($base_dir . 'files/env'))
	{
		mkdir($base_dir . 'files/env', 0755, true);
	}
	touch($base_dir . 'files/env/easyinstall_last');

	$install_config = [
		'db_type' => 'mysqli_innodb',
		'db_port' => $db['PORT'],
		'db_hostname' => $db['HOST'],
		'db_userid' => $db['USER'],
		'db_password' => $db['PASS'],
		'db_database' => $db['NAME'],
		'db_table_prefix' => $db['PREFIX'],
		'db_charset' => 'utf8mb4',
		'use_rewrite' => 'N',
		'time_zone' => '+0900',
		'email_address' => 'admin@test.invalid',
		'password' => 'sociallogin-test-1234',
		'password2' => 'sociallogin-test-1234',
		'nick_name' => 'admin',
		'user_id' => 'admin',
		'lang_type' => 'ko',
	];
	file_put_contents($base_dir . 'config/install.config.php', '<?php $install_config = ' . var_export($install_config, true) . ';');

	// 설치 전에는 코어가 RX_BASEURL을 정의하지 않는다.
	define('RX_BASEURL', '/');
	slBootContext($base_dir);

	$output = getController('install')->procInstall((object)$install_config);
	if (!$output->toBool() || !file_exists($base_dir . 'files/config/config.php'))
	{
		slAbort('라이믹스 설치 실패: ' . $output->getMessage());
	}

	// 실제 메일과 문자를 보내지 않는다.
	Rhymix\Framework\Config::set('mail.type', 'dummy');
	Rhymix\Framework\Config::set('sms.type', 'dummy');
	if (!Rhymix\Framework\Config::save())
	{
		slAbort('테스트용 설정을 저장하지 못했습니다.');
	}

	touch($marker);
}

/**
 * SL_CACHE로 라이믹스의 캐시 설정을 바꾼다. 웹서버를 띄우는 테스트에도 적용되도록 설정 파일에 저장한다.
 *
 * 코어는 memcached에 접속하지 못하면 조용히 캐시 없이 동작하므로, 실제로 저장되는지 확인한다.
 */
function slApplyCache(string $type): void
{
	if (!in_array($type, ['off', 'memcached'], true))
	{
		slAbort("SL_CACHE는 off 또는 memcached여야 합니다: {$type}");
	}
	$config = $type === 'off' ? ['type' => 'dummy'] : ['type' => 'memcached', 'ttl' => 86400, 'servers' => [getenv('SL_CACHE_SERVER') ?: 'memcached://127.0.0.1:11211']];
	Rhymix\Framework\Config::set('cache', $config);
	if (!Rhymix\Framework\Config::save())
	{
		slAbort('캐시 설정을 저장하지 못했습니다.');
	}
	Rhymix\Framework\Cache::init($config);
	Rhymix\Framework\Cache::clearAll();
	Rhymix\Framework\Cache::set('sociallogin:test', 'ok', 60);
	if ($type === 'memcached' && (Rhymix\Framework\Cache::getDriverName() !== 'memcached' || Rhymix\Framework\Cache::get('sociallogin:test') !== 'ok'))
	{
		slAbort("memcached를 사용할 수 없습니다. PHP 확장과 서버({$config['servers'][0]})를 확인하세요.");
	}
}

$base_dir = dirname(__DIR__, 3) . '/';
$marker = $base_dir . 'files/env/sociallogin_test_site';
chdir($base_dir);

// REQUEST_URI를 채우면 코어가 웹 요청으로 처리하므로 비워 둔다(common/constants.php).
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['QUERY_STRING'] = '';

if (!file_exists($base_dir . 'files/config/config.php'))
{
	slInstallRhymix($base_dir, $marker);

	// 설치 직후의 Context는 설치 중 상태이므로 새 프로세스에서 다시 시작한다.
	passthru(implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY], $_SERVER['argv']))), $exit_code);
	exit($exit_code);
}

if (!file_exists($marker))
{
	slAbort("이미 설치된 사이트에서는 실행할 수 없습니다. 회원과 설정이 지워질 수 있으므로 빈 라이믹스 사본에서 실행하세요(tests/README.md).");
}

slBootContext($base_dir);
slApplyCache(getenv('SL_CACHE') ?: 'off');

if (!Rhymix\Framework\DB::getInstance()->isConnected())
{
	slAbort('DB에 접속하지 못했습니다.');
}

if (!Rhymix\Framework\DB::getInstance()->isTableExists('sociallogin'))
{
	$output = getController('install')->installModule('sociallogin', './modules/sociallogin');
	if (!$output->toBool())
	{
		slAbort('sociallogin 설치 실패: ' . $output->getMessage());
	}
}
// 트리거는 업데이트할 때 등록된다. 코어 모듈도 관리자가 업데이트를 마친 사이트와 같은 상태로 만든다.
foreach (['member', 'spamfilter', 'sociallogin'] as $module)
{
	$output = getController('install')->updateModule($module);
	if ($output instanceof BaseObject && !$output->toBool())
	{
		slAbort("{$module} 업데이트 실패: " . $output->getMessage());
	}
}

// 라이브러리는 드라이버가 처음 만들어질 때 불러오지만, 테스트용 제공자가 먼저 사용하므로 직접 불러온다.
require_once dirname(__DIR__) . '/vendor/autoload.php';
foreach (['Clock', 'Runner', 'MockHttp', 'Idp', 'Fixture', 'TestCase', 'WebServer'] as $name)
{
	require_once __DIR__ . '/lib/' . $name . '.php';
}
