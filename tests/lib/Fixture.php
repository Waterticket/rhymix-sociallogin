<?php

namespace Rhymix\Modules\Sociallogin\Tests\Lib;

use Context;
use MemberModel;
use ModuleController;
use Rhymix\Framework\Cache;
use Rhymix\Framework\DB;
use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Drivers;

/**
 * 테스트용 회원, SNS 연결, 설정, 요청
 *
 * 관리자를 제외한 회원을 모두 지우므로 tests/bootstrap.php가 설치한 사이트에서만 사용한다.
 */
class Fixture
{
	public const PASSWORD = 'Member-pass-1234';

	/** 모든 서비스의 키가 입력된 설정 */
	public const CONFIG = [
		'skin' => 'modern', 'mskin' => 'modern',
		'sns_login' => 'Y', 'default_signup' => 'Y', 'sns_manage' => 'Y', 'sns_profile' => 'Y',
		'sns_keep_signed' => 'N', 'sns_suspended_account' => 'N', 'sns_follower_count' => 0,
		'delete_member_forbid' => 'N', 'use_for_phone_auth' => 'N', 'delete_auto_log_record' => 0,
		'sns_services' => ['twitter', 'google', 'naver', 'kakao', 'apple', 'oidc'],
		'google_client_id' => 'google-id', 'google_client_secret' => 'google-secret',
		'naver_client_id' => 'naver-id', 'naver_client_secret' => 'naver-secret',
		'kakao_client_id' => 'kakao-id', 'kakao_client_secret' => 'kakao-secret',
		'twitter_client_id' => 'x-id', 'twitter_client_secret' => 'x-secret',
	];

	protected static ?string $_member_config = null;
	protected static array $_request_keys = [];

	/** 모든 테스트가 같은 상태에서 시작하도록 되돌린다. */
	public static function reset(): void
	{
		self::cleanUp();
		MockHttp::reset();
		Clock::$now = null;
		self::memberConfig();
		self::config();
	}

	public static function cleanUp(): void
	{
		$oDB = DB::getInstance();
		while ($oDB->getTransactionLevel() > 0)
		{
			$oDB->rollback();
		}
		foreach (['sociallogin', 'sociallogin_user', 'sociallogin_logs', 'member_auth_log', 'member_auth_mail', 'member_auth_sms', 'member_agreed'] as $table)
		{
			$oDB->query("DELETE FROM `{$table}`");
		}
		if ($oDB->isTableExists('sociallogin_log'))
		{
			$oDB->dropTable('sociallogin_log');
		}
		$oDB->query("DELETE FROM `module_config` WHERE module = 'spamfilter'");
		$oDB->query("DELETE FROM `member` WHERE is_admin <> 'Y'");
		Cache::clearAll();
		$_SESSION = [];
		$_POST = $_COOKIE = [];
		self::newRequest();
	}

	/** 한 요청 안에서만 유지되는 값을 비워 다음 요청처럼 만든다. 세션과 DB는 유지된다. */
	public static function newRequest(array $vars = []): void
	{
		foreach (self::$_request_keys as $key)
		{
			Context::set($key, null, true);
		}
		Context::clearRequestVars();
		self::$_request_keys = array_keys($vars);
		foreach ($vars as $key => $value)
		{
			Context::set($key, $value, true);
		}
		Context::setRequestMethod('GET');

		unset($GLOBALS['_module_instances_'], $GLOBALS['__ModuleConfig__'], $GLOBALS['__member_info__'], $GLOBALS['__member_groups__']);
		(new \ReflectionProperty(MemberModel::class, '_member_config'))->setValue(null, null);
		(new \ReflectionProperty(Drivers\Base::class, '_instances'))->setValue(null, []);
		Base::$config = null;

		$user = Session::getMemberInfo(true);
		Context::set('is_logged', $user->isMember());
		Context::set('logged_info', $user->isMember() ? $user : null);
	}

	/** 새 요청으로 모듈의 액션을 실행한다. */
	public static function call(string $class, string $act, array $vars = [])
	{
		self::newRequest($vars);
		$class = 'Rhymix\\Modules\\Sociallogin\\Controllers\\' . $class;
		$controller = $class::getInstance();
		$controller->act = $act;
		$output = $controller->$act();
		return $output instanceof \BaseObject ? $output : $controller;
	}

	public static function config(array $values = []): void
	{
		$config = (object)($values + self::CONFIG);
		$config->oidc_providers ??= ['oidc' => Idp::provider()];
		self::saveConfig('sociallogin', $config);
	}

	/** 회원 모듈 설정. 약관, 메일 인증, 캡차를 모두 끈 상태가 기본값이다. */
	public static function memberConfig(array $values = [], array $required_fields = []): void
	{
		if (self::$_member_config === null)
		{
			self::$_member_config = serialize(MemberModel::getMemberConfig());
		}
		$config = unserialize(self::$_member_config);
		foreach ($values + ['enable_confirm' => 'N', 'agreements' => [], 'after_login_url' => null, 'profile_image' => 'Y'] as $key => $value)
		{
			$config->{$key} = $value;
		}
		foreach ($config->signupForm as $item)
		{
			if (in_array($item->name, $required_fields, true))
			{
				$item->required = $item->isUse = true;
			}
		}
		self::saveConfig('member', $config);
	}

	/** 약관 두 개(필수, 선택)를 사용하는 설정 */
	public static function agreements(): array
	{
		return [
			1 => (object)['title' => '이용약관', 'content' => '내용', 'type' => 'required'],
			2 => (object)['title' => '광고 수신', 'content' => '내용', 'type' => 'optional'],
			3 => (object)['title' => '예전 약관', 'content' => '내용', 'type' => 'disabled'],
		];
	}

	public static function enableCaptcha(): void
	{
		self::saveConfig('spamfilter', (object)['captcha' => (object)[
			'type' => 'turnstile', 'site_key' => 'site', 'secret_key' => 'secret', 'theme' => 'auto', 'size' => 'normal',
			'target_devices' => ['pc' => true, 'mobile' => true], 'target_actions' => ['signup' => true],
			'target_users' => 'everyone', 'target_frequency' => 'every_time',
		]]);
	}

	public static function saveConfig(string $module, object $config): void
	{
		$output = ModuleController::getInstance()->insertModuleConfig($module, $config);
		if (!$output->toBool())
		{
			throw new \RuntimeException($output->getMessage());
		}
		self::newRequest();
	}

	/** 저장된 설정을 DB에서 그대로 읽는다. */
	public static function savedConfig(): object
	{
		return unserialize(self::rows("SELECT config FROM module_config WHERE module = 'sociallogin'")[0]->config);
	}

	public static function member(array $values = []): int
	{
		$member_srl = getNextSequence();
		$name = 'member' . $member_srl;
		$values += [
			'member_srl' => $member_srl, 'user_id' => $name, 'email_address' => $name . '@test.invalid',
			'password' => \Rhymix\Framework\Password::hashPassword(self::PASSWORD, 'sha256'),
			'user_name' => $name, 'nick_name' => $name, 'is_admin' => 'N', 'denied' => 'N', 'status' => 'APPROVED',
			'list_order' => -$member_srl, 'regdate' => date('YmdHis', time() - 86400), 'last_login' => date('YmdHis'),
		];
		[$values['email_id'], $values['email_host']] = explode('@', $values['email_address']);
		self::_insert('member', $values);
		return $member_srl;
	}

	/** 회원에 SNS를 연결한다. $at_signup이 false이면 가입한 뒤에 추가로 연결한 것으로 저장한다. */
	public static function link(int $member_srl, string $service, string $service_id, bool $at_signup = true, array $values = []): void
	{
		self::_insert('sociallogin', $values + [
			'member_srl' => $member_srl, 'service' => $service, 'service_id' => $service_id, 'name' => 'SNS 이름', 'linkage' => 'N',
			'regdate' => $at_signup ? self::rows('SELECT regdate FROM member WHERE member_srl = ?', [$member_srl])[0]->regdate : date('YmdHis'),
		]);
		self::_insert('sociallogin_user', ['service' => $service, 'service_id' => $service_id, 'regdate' => date('YmdHis')]);
	}

	public static function login(?int $member_srl): void
	{
		if ($member_srl)
		{
			Session::login($member_srl, false);
		}
		else
		{
			$_SESSION['RHYMIX']['login'] = $_SESSION['member_srl'] = false;
			$_SESSION['is_logged'] = false;
		}
		self::newRequest();
	}

	public static function loginAdmin(): void
	{
		self::login((int)self::rows("SELECT member_srl FROM member WHERE is_admin = 'Y'")[0]->member_srl);
	}

	/** SNS 인증을 시작한 세션 */
	public static function startAuth(string $service, string $type = 'login'): void
	{
		$_SESSION['sociallogin_auth'] = [
			'service' => $service, 'type' => $type, 'mid' => 'board', 'redirect' => '',
			'state' => 'state-1', 'nonce' => 'nonce-1', 'code_verifier' => 'verifier-1',
		];
	}

	/** SNS에서 돌아온 콜백을 처리한다. Google 프로필은 $profile로 바꿀 수 있다. */
	public static function google(array $profile = [], string $type = 'login')
	{
		self::startAuth('google', $type);
		MockHttp::on('POST', 'https://oauth2.googleapis.com/token', ['access_token' => 'google-access', 'refresh_token' => 'google-refresh']);
		MockHttp::on('POST', 'https://oauth2.googleapis.com/revoke', MockHttp::response(200));
		MockHttp::on('GET', Drivers\Google::GOOGLE_USERINFO_URI, $profile + [
			'sub' => 'google-1', 'email' => 'sns@test.invalid', 'email_verified' => true, 'name' => '홍길동',
		]);
		return self::call('Connect', 'procSocialloginCallback', ['service' => 'google', 'code' => 'code-1', 'state' => 'state-1']);
	}

	public static function rows(string $query, array $args = []): array
	{
		return DB::getInstance()->query($query, $args)->fetchAll();
	}

	/** 예전 버전의 인증 기록 테이블을 기록 하나와 함께 만든다. cleanUp()에서 지운다. */
	public static function legacyLogTable(): void
	{
		DB::getInstance()->createTable('', '<table name="sociallogin_log">
			<column name="member_srl" type="number" size="11" notnull="notnull" default="0" index="idx_member_srl" />
			<column name="category" type="varchar" size="40" notnull="notnull" index="idx_category" />
			<column name="content" type="text" notnull="notnull" />
			<column name="act" type="varchar" size="250" />
			<column name="micro_time" type="varchar" size="40" notnull="notnull" />
			<column name="ipaddress" type="varchar" size="128" notnull="notnull" index="idx_ipaddress" />
			<column name="regdate" type="date" index="idx_regdate" />
		</table>');
		self::_insert('sociallogin_log', ['category' => 'login', 'content' => '예전 기록', 'micro_time' => '1', 'ipaddress' => '127.0.0.1', 'regdate' => '20200101000000']);
	}

	/** 인증 기록의 [분류, 서비스, 결과, 오류 코드] */
	public static function logs(): array
	{
		return array_map('array_values', array_map('get_object_vars', self::rows('SELECT category, service, result, error_code FROM sociallogin_logs ORDER BY log_srl')));
	}

	public static function count(string $table, string $where = '1 = 1', array $args = []): int
	{
		return (int)self::rows("SELECT COUNT(*) AS cnt FROM `{$table}` WHERE {$where}", $args)[0]->cnt;
	}

	/** 관리자를 제외한 회원 수 */
	public static function memberCount(): int
	{
		return self::count('member', "is_admin <> 'Y'");
	}

	protected static function _insert(string $table, array $values): void
	{
		DB::getInstance()->query(sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $table, implode('`, `', array_keys($values)), implode(', ', array_fill(0, count($values), '?'))), array_values($values));
	}
}
