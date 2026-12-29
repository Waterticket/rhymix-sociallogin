<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\DB;
use Rhymix\Modules\Sociallogin\Models\Config;
use Rhymix\Modules\Sociallogin\Models\Service;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\Idp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;
use Rhymix\Modules\Sociallogin\Tests\Lib\WebServer;

/**
 * 웹서버에 실제 HTTP 요청을 보내 로그인 과정 전체를 확인한다.
 *
 * 테스트용 OpenID Connect 제공자는 인증 코드, 시크릿, PKCE, redirect_uri를 실제로 검사한다.
 */
class HttpFlowTest extends TestCase
{
	protected const SITE = 'http://localhost/index.php';

	protected static string $_dir = '';
	protected static string $_idp = '';

	public function setUp(): void
	{
		parent::setUp();
		if (self::$_dir === '')
		{
			self::$_dir = sys_get_temp_dir() . '/sociallogin_idp_' . bin2hex(random_bytes(6));
			mkdir(self::$_dir, 0700);
			file_put_contents(self::$_dir . '/key.pem', Idp::privateKey('rsa-1'));
			file_put_contents(self::$_dir . '/jwk.json', json_encode(Idp::jwk('rsa-1')));
			self::$_idp = WebServer::start(self::$_dir);
			register_shutdown_function(function () {
				WebServer::stop();
				array_map('unlink', glob(self::$_dir . '/*'));
				rmdir(self::$_dir);
			});
		}
		$this->_user('user-1');
		Fixture::config(['apple_client_id' => 'a', 'oidc_providers' => ['oidc' => Idp::provider(['issuer' => self::$_idp])]]);
	}

	protected function _user(string $sub): void
	{
		file_put_contents(self::$_dir . '/user.json', json_encode(['sub' => $sub, 'name' => $sub, 'email' => $sub . '@test.invalid', 'email_verified' => true]));
	}

	protected function _get(string $act, array &$cookies, array $vars = []): object
	{
		return WebServer::request(self::SITE . '?' . http_build_query(['act' => $act] + $vars + (isset($vars['module']) ? [] : ['mid' => 'member'])), $cookies);
	}

	protected function _post(string $act, array &$cookies, array $vars = [], array $headers = ['Origin: http://localhost', 'Sec-Fetch-Site: same-origin']): object
	{
		return WebServer::request(self::SITE, $cookies, ['module' => 'sociallogin', 'act' => $act] + $vars, $headers);
	}

	/** 로그인 버튼을 누르고 제공자의 인증을 마친 뒤 사이트로 돌아갈 주소를 구한다. */
	protected function _authorize(array &$cookies, string $type = 'login'): string
	{
		$response = $this->_get('dispSocialloginConnectSns', $cookies, ['service' => 'oidc', 'type' => $type]);
		$this->ok(str_starts_with($response->location, self::$_idp . '/authorize?'), "제공자로 이동해야 한다: {$response->status} {$response->location}");
		return WebServer::request($response->location)->location;
	}

	protected function _login(array &$cookies): object
	{
		return WebServer::request($this->_authorize($cookies), $cookies);
	}

	/** 최고관리자로 로그인한 브라우저의 쿠키 */
	protected function _adminCookies(): array
	{
		$this->_user('admin-sns');
		Fixture::link((int)Fixture::rows("SELECT member_srl FROM member WHERE is_admin = 'Y'")[0]->member_srl, 'oidc', 'admin-sns');
		$cookies = [];
		$this->_login($cookies);
		return $cookies;
	}

	/** SNS 관리 화면은 로그인한 회원만 볼 수 있으므로 로그인 여부를 확인하는 데 사용한다. */
	protected function _isLogged(array $cookies): bool
	{
		return str_contains($this->_get('dispSocialloginSnsManage', $cookies)->body, 'service=google');
	}

	public function testSignupLoginAndReplay(): void
	{
		$cookies = [];
		$callback = $this->_authorize($cookies);
		$response = WebServer::request($callback, $cookies);
		$this->ok(preg_match('~^(http://localhost)?/(?!/)~', $response->location) === 1, "로그인 후 이동: {$response->status} {$response->location}");
		$this->same([1, 'oidc', 'user-1'], [Fixture::memberCount(), Fixture::rows('SELECT service FROM sociallogin')[0]->service, Fixture::rows('SELECT service_id FROM sociallogin')[0]->service_id]);
		$this->same(true, $this->_isLogged($cookies));

		// 같은 콜백 주소를 다른 브라우저에서 열어도 로그인되지 않아야 한다
		$other = [];
		WebServer::request($callback, $other);
		$this->same(false, $this->_isLogged($other), '콜백 주소 재사용');

		$again = [];
		$this->_login($again);
		$this->same([true, 1], [$this->_isLogged($again), Fixture::memberCount()], '다시 로그인하면 같은 회원이다');
	}

	/** 가입이나 로그인을 마친 경우에만 '최근 로그인'으로 표시할 서비스를 저장한다. */
	public function testLastLoginCookie(): void
	{
		$last = fn(array $cookies) => $cookies[Config::LAST_SERVICE_COOKIE] ?? null;
		$cookies = [];
		$callback = $this->_authorize($cookies);
		$this->same(null, $last($cookies), '인증을 시작하기만 한 경우');
		WebServer::request($callback, $cookies);
		$this->same('oidc', $last($cookies), '바로 가입');
		$again = [];
		$this->_login($again);
		$this->same('oidc', $last($again), '기존 회원의 로그인');

		// 쿠키가 남아 있는 상태에서 다시 로그인하면 지운 후 다시 저장한다
		$browser = [Config::LAST_SERVICE_COOKIE => 'google'];
		$this->_login($browser);
		$this->same('oidc', $last($browser), '다른 서비스로 로그인한 적이 있는 브라우저');

		$member_srl = Fixture::member();
		foreach (['wrong' => 'oidc', Fixture::PASSWORD => 'deleted'] as $password => $expected)
		{
			$browser = [Config::LAST_SERVICE_COOKIE => 'oidc'];
			$this->_get('dispMemberLoginForm', $browser);
			WebServer::request(self::SITE, $browser, ['module' => 'member', 'act' => 'procMemberLogin', 'user_id' => "member{$member_srl}@test.invalid", 'password' => $password], ['Origin: http://localhost', 'Sec-Fetch-Site: same-origin']);
			$this->same([$expected, $expected === 'deleted'], [$last($browser), $this->_isLogged($browser)], "비밀번호 로그인: {$password}");
		}

		// 기록을 끄면 저장하지 않고 남아 있는 쿠키를 지운다
		$oidc = ['oidc_providers' => ['oidc' => Idp::provider(['issuer' => self::$_idp])]];
		Fixture::config(['use_last_login' => 'N'] + $oidc);
		foreach (['쿠키 없음' => [[], null], '쿠키 있음' => [[Config::LAST_SERVICE_COOKIE => 'oidc'], 'deleted']] as $label => [$browser, $expected])
		{
			$this->_login($browser);
			$this->same([$expected, true], [$last($browser), $this->_isLogged($browser)], "기록을 끈 상태의 로그인: {$label}");
		}
		Fixture::config($oidc);

		DB::getInstance()->query("UPDATE `member` SET denied = 'Y', status = 'DENIED' WHERE is_admin <> 'Y'");
		\Rhymix\Framework\Cache::clearAll();
		$denied = [];
		$this->_login($denied);
		$this->same(null, $last($denied), '차단된 회원');

		// 추가 정보를 입력하는 가입은 다른 액션에서 끝난다
		Fixture::memberConfig(['agreements' => Fixture::agreements()]);
		$this->_user('user-2');
		$cookies = [];
		$this->_login($cookies);
		$this->_post('procSocialloginMemberAgreement', $cookies, ['accept_agreement' => [1 => 'Y']]);
		$this->same(null, $last($cookies), '가입을 마치기 전');
		$this->_post('procSocialloginMemberSignup', $cookies, ['nick_name' => 'nick2']);
		$this->same('oidc', $last($cookies), '추가 정보를 입력한 가입');

		// 로그인한 회원의 본인 확인은 로그인이 아니다
		unset($cookies[Config::LAST_SERVICE_COOKIE]);
		WebServer::request($this->_authorize($cookies, 'recheck'), $cookies);
		$this->same([true, null], [$this->_isLogged($cookies), $last($cookies)], '본인 확인');
	}

	public function testGoogleOneTapScreenAndRequests(): void
	{
		$tag = 'id="sociallogin_google_one_tap"';
		$cookies = [];
		$this->ok(!str_contains($this->_get('dispMemberLoginForm', $cookies)->body, $tag), '꺼져 있으면 표시하지 않는다');
		$this->ok(!str_contains($this->_post('procSocialloginGoogleOneTapNonce', $cookies)->body, '"nonce"'), '꺼져 있으면 nonce를 발급하지 않는다');

		Fixture::config(['use_google_one_tap' => 'Y', 'oidc_providers' => ['oidc' => Idp::provider(['issuer' => self::$_idp])]]);
		$body = $this->_get('dispMemberLoginForm', $cookies)->body;
		$this->ok(str_contains($body, $tag) && str_contains($body, 'google_one_tap.js') && str_contains($body, 'google-id'), '로그인하지 않은 방문자에게 표시한다');
		$this->ok(!str_contains($body, 'google-secret'), '시크릿을 노출하지 않는다');

		$headers = ['Origin: http://localhost', 'Sec-Fetch-Site: same-origin', 'X-AJAX-Compat: JSON'];
		$nonce = json_decode($this->_post('procSocialloginGoogleOneTapNonce', $cookies, [], $headers)->body)->nonce ?? '';
		$this->same(64, strlen($nonce));
		$this->same($nonce, json_decode($this->_post('procSocialloginGoogleOneTapNonce', $cookies, [], $headers)->body)->nonce ?? '', '여러 탭에서 같은 값을 사용한다');
		$this->ok(!str_contains($this->_post('procSocialloginGoogleOneTapNonce', $cookies, [], ['Origin: https://evil.test', 'Sec-Fetch-Site: cross-site', 'X-AJAX-Compat: JSON'])->body, $nonce), '다른 사이트의 요청');
		$response = json_decode($this->_post('procSocialloginGoogleOneTap', $cookies, ['credential' => 'a.b.c'], $headers)->body);
		$this->ok(($response->error ?? 0) !== 0 && str_contains($response->message ?? '', 'Google'), '잘못된 토큰은 안내 문구와 함께 거부한다');

		$this->_login($cookies);
		$this->ok(!str_contains($this->_get('dispSocialloginSnsManage', $cookies)->body, $tag), '로그인한 회원에게는 표시하지 않는다');
	}

	/** 공격자가 자신의 인증 결과를 다른 사람에게 열게 하는 로그인 CSRF */
	public function testCallbackFromAnotherSession(): void
	{
		$attacker = $victim = [];
		$callback = $this->_authorize($attacker);
		$this->_authorize($victim);
		WebServer::request($callback, $victim);
		$this->same([false, 0], [$this->_isLogged($victim), Fixture::memberCount()]);
	}

	public function testLoginRenewsSession(): void
	{
		$cookies = [];
		$callback = $this->_authorize($cookies);
		$before = $cookies;
		WebServer::request($callback, $cookies);
		$this->_get('dispSocialloginSnsManage', $cookies);
		$this->same(true, $this->_isLogged($cookies));
		$this->same(false, $this->_isLogged($before), '로그인 전의 세션 쿠키로는 로그인 상태가 되지 않아야 한다');
	}

	public function testRecheckRedirects(): void
	{
		$cookies = [];
		$this->_login($cookies);
		foreach (['dispMemberLeave', 'dispMemberModifyInfo', 'dispMemberModifyPassword'] as $act)
		{
			$response = $this->_get($act, $cookies);
			$this->ok(str_contains($response->location, 'dispSocialloginMemberAuthRecheck'), "{$act}: {$response->status} {$response->location}");
		}
		$response = WebServer::request($this->_authorize($cookies, 'recheck'), $cookies);
		$this->ok(str_contains($response->location, 'dispSocialloginMemberModifyPassword'), "인증 후 이동: {$response->location}");
		$this->same(200, WebServer::request('http://localhost' . preg_replace('!^http://localhost!', '', $response->location), $cookies)->status);
	}

	public function testStateChangesNeedPostFromSameSite(): void
	{
		$cookies = [];
		$this->_login($cookies);
		$this->_get('dispSocialloginSnsManage', $cookies);
		$this->_get('procSocialloginSnsClear', $cookies, ['module' => 'sociallogin', 'service' => 'oidc']);
		$this->same(1, Fixture::count('sociallogin'), 'GET 요청');
		$this->_post('procSocialloginSnsClear', $cookies, ['service' => 'oidc'], ['Origin: https://evil.test', 'Sec-Fetch-Site: cross-site']);
		$this->same(1, Fixture::count('sociallogin'), '다른 사이트에서 보낸 요청');
		$this->_post('procSocialloginSnsClear', $cookies, ['service' => 'oidc']);
		$this->same(0, Fixture::count('sociallogin'), '정상 요청');
	}

	public function testAdminActionsNeedAdmin(): void
	{
		$guest = $member = [];
		$this->_login($member);
		$before = Fixture::savedConfig();
		foreach (array_keys((array)\ModuleModel::getModuleActionXml('sociallogin')->action) as $act)
		{
			if (!str_contains($act, 'Admin'))
			{
				continue;
			}
			foreach (['비회원' => &$guest, '일반 회원' => &$member] as $label => &$cookies)
			{
				$vars = ['module' => 'admin', 'service' => 'google', 'enabled' => 'N', 'confirm_delete' => 'Y'];
				$response = str_starts_with($act, 'proc') ? $this->_post($act, $cookies, $vars) : $this->_get($act, $cookies, $vars);
				$this->ok(!str_contains($response->body, 'google-secret') && !str_contains($response->body, 'sla-tabs'), "{$act}: {$label}에게 관리자 화면이 보이면 안 된다");
			}
			unset($cookies);
		}
		$this->same(serialize($before), serialize(Fixture::savedConfig()), '설정이 바뀌면 안 된다');

		// 같은 요청을 관리자가 보내면 처리되므로, 위에서 막은 것은 권한 때문이다
		$admin = $this->_adminCookies();
		$this->_post('procSocialloginAdminToggleService', $admin, ['service' => 'google', 'enabled' => 'N']);
		$this->same(false, in_array('google', Fixture::savedConfig()->sns_services, true), '관리자의 요청');
	}

	/** 대시보드는 모듈의 첫 화면이며, 통계는 관리자가 같은 사이트에서 POST로 요청한 경우에만 다시 집계한다. */
	public function testDashboard(): void
	{
		$this->same('dispSocialloginAdminDashboard', \ModuleModel::getModuleActionXml('sociallogin')->admin_index_act);
		$admin = $this->_adminCookies();
		$member = $guest = [];
		$this->_user('user-1');
		$this->_login($member);
		$generated = function(string $period = '') use (&$admin) {
			$response = $this->_get('dispSocialloginAdminDashboard', $admin, ['module' => 'admin', 'period' => $period]);
			$content = substr($response->body, intval(strpos($response->body, '<div class="sl-admin">')));
			$this->ok($response->status === 200 && preg_match('!<nav aria-label="[^"]*">\s*<a [^>]*act=dispSocialloginAdminDashboard"[^>]*aria-current="page"!', $response->body) === 1, "첫 번째 탭: {$response->status}");
			preg_match('!<dt>인증 성공률</dt>\s*<dd>([^<]*)</dd>\s*<dd>완료 (\d+)건!', $content, $matches);
			return intval($matches[2] ?? -1);
		};
		$before = $generated('24h');
		$this->ok($before >= 2, "실제 로그인을 집계한다: {$before}");

		$act = 'procSocialloginAdminRefreshDashboard';
		DB::getInstance()->query("INSERT INTO `sociallogin_logs` (category, service, result, content, act, ipaddress, regdate) VALUES ('login', 'oidc', 'success', '', 'procSocialloginCallback', '127.0.0.1', ?)", [date('Y-m-d H:i:s')]);
		if (getenv('SL_CACHE') === 'memcached')
		{
			$this->_get($act, $admin, ['module' => 'sociallogin']);
			$this->_post($act, $guest);
			$this->_post($act, $member);
			$this->_post($act, $admin, [], ['Origin: https://evil.test', 'Sec-Fetch-Site: cross-site']);
			$this->same($before, $generated('24h'), 'GET, 관리자가 아닌 사용자, 다른 사이트의 요청으로는 캐시를 지우지 않는다');
		}
		foreach (['24h' => '24h', '"><b>' => '7d'] as $period => $expected)
		{
			$response = $this->_post($act, $admin, ['period' => $period]);
			$this->ok(str_ends_with($response->location, 'act=dispSocialloginAdminDashboard&period=' . $expected), $response->location);
		}
		$this->same($before + 1, $generated('24h'), '다시 집계한다');

		$response = $this->_post('procSocialloginAdminToggleSetupGuide', $admin, ['hide' => 'N', 'return_act' => 'dispSocialloginAdminDashboard']);
		$this->ok(str_ends_with($response->location, 'act=dispSocialloginAdminDashboard'), $response->location);
	}

	/** 예전 인증 기록 테이블의 안내는 모든 관리자 화면에 표시하고, 관리자가 POST로 요청한 경우에만 삭제한다. */
	public function testLegacyLogTable(): void
	{
		$act = 'procSocialloginAdminDropLegacyLogTable';
		$admin = $this->_adminCookies();
		$member = $guest = [];
		$this->_user('user-1');
		$this->_login($member);
		$pages = ['Dashboard' => [], 'SettingApi' => [], 'ServiceForm' => ['service' => 'google'], 'ServiceTest' => ['service' => 'google'], 'Setting' => [], 'LogRecord' => [], 'SnsList' => [], 'Migration' => []];
		$check = function(bool $expected) use ($pages, $act, &$admin) {
			foreach ($pages + ['ServiceForm ' => ['service' => 'oidc']] as $name => $vars)
			{
				$response = $this->_get('dispSocialloginAdmin' . trim($name), $admin, ['module' => 'admin'] + $vars);
				$this->ok($response->status === 200 && str_contains($response->body, 'sla-tabs'), "{$name}: {$response->status}");
				$this->same($expected, str_contains($response->body, 'value="' . $act . '"'), "{$name}: 예전 테이블 안내");
				// 스크립트는 첫 번째 .sl-admin만 처리한다
				$this->same(1, substr_count($response->body, 'class="sl-admin"'), "{$name}: .sl-admin은 하나만 있어야 한다");
			}
		};
		$check(false);
		Fixture::legacyLogTable();
		$check(true);

		foreach (['sociallogin', 'admin'] as $module)
		{
			$this->_get($act, $admin, ['module' => $module]);
			$this->_post($act, $guest, ['module' => $module]);
			$this->_post($act, $member, ['module' => $module]);
		}
		$this->_post($act, $admin, [], ['Origin: https://evil.test', 'Sec-Fetch-Site: cross-site']);
		$this->same(1, Fixture::count('sociallogin_log'), 'GET, 관리자가 아닌 사용자, 다른 사이트의 요청으로는 삭제하지 않는다');

		$count = Fixture::count('sociallogin_logs');
		foreach (['예전 인증 기록 테이블을 삭제했습니다.', '삭제할 예전 인증 기록 테이블이 없습니다.'] as $message)
		{
			$response = $this->_post($act, $admin, ['return_act' => 'dispSocialloginAdminLogRecord']);
			$this->ok(str_contains($response->location, 'act=dispSocialloginAdminLogRecord'), $response->location);
			$this->same([false, $count], [DB::getInstance()->isTableExists('sociallogin_log'), Fixture::count('sociallogin_logs')]);
			$this->ok(str_contains($this->_get('dispSocialloginAdminLogRecord', $admin, ['module' => 'admin'])->body, $message), $message);
		}
		$check(false);
	}

	/** 파일을 올린 뒤 관리자가 모듈을 업데이트하기 전에도 사이트를 사용할 수 있어야 한다. */
	public function testSiteWorksBeforeUpdate(): void
	{
		Fixture::legacyLogTable();
		DB::getInstance()->dropTable('sociallogin_logs');
		try
		{
			$admin = $this->_adminCookies();
			foreach (['Dashboard', 'Setting', 'LogRecord'] as $name)
			{
				$response = $this->_get('dispSocialloginAdmin' . $name, $admin, ['module' => 'admin']);
				$this->ok($response->status === 200 && str_contains($response->body, 'sla-tabs'), "{$name}: {$response->status}");
			}
			$this->same(true, $this->_isLogged($admin), '로그인');
			$this->same(1, Fixture::count('sociallogin_log'), '예전 테이블에는 기록하지 않는다');
		}
		finally
		{
			\Rhymix\Modules\Sociallogin\Install::getInstance()->moduleUpdate();
		}
		$this->same(true, DB::getInstance()->isTableExists('sociallogin_logs'));
	}

	/** Apple의 POST에는 세션 쿠키가 없으므로, 결과를 보관하고 GET으로 다시 이동시킨다. */
	public function testAppleRelay(): void
	{
		$url = self::SITE . '?module=sociallogin&act=procSocialloginCallback&service=apple';
		$cookies = [];
		$response = WebServer::request($url, $cookies, ['code' => 'secret-code', 'state' => 's', 'user' => '{}'], ['Origin: https://appleid.apple.com', 'Sec-Fetch-Site: cross-site']);
		$this->ok($response->status === 303 && preg_match('/[?&]response_key=[a-zA-Z0-9]{32}/', $response->location) === 1, "{$response->status} {$response->location}");
		$this->ok(!str_contains($response->location, 'secret-code'), '인증 코드를 주소에 노출하지 않는다');
		$this->same(false, $response->set_cookie, '기존 세션 쿠키를 덮어쓰지 않는다');

		foreach (['state 없음' => ['code' => 'c'], '너무 긴 값' => ['code' => str_repeat('a', 4097), 'state' => 's'], '배열' => ['code' => ['c'], 'state' => 's'], '너무 긴 오류' => ['state' => 's', 'error' => str_repeat('a', 101)]] as $label => $post)
		{
			$cookies = [];
			$this->ok(WebServer::request($url, $cookies, $post)->status !== 303, "{$label}: 거부해야 한다");
		}
		$cookies = [];
		$this->same(303, WebServer::request($url, $cookies, ['state' => 's', 'error' => str_repeat('a', 100)])->status, '100바이트까지는 허용한다');

		// 로그인을 시작한 브라우저에서 취소한 경우
		Fixture::config(['apple_client_id' => 'a', 'apple_team_id' => 'TEAM', 'apple_file_key' => 'KEYID', 'apple_file_path' => self::$_dir . '/key.pem']);
		$browser = [];
		parse_str(strval(parse_url($this->_get('dispSocialloginConnectSns', $browser, ['service' => 'apple', 'type' => 'login'])->location, PHP_URL_QUERY)), $query);
		$cookies = [];
		$response = WebServer::request($url, $cookies, ['state' => $query['state'] ?? '', 'error' => 'user_cancelled_authorize'], ['Origin: https://appleid.apple.com', 'Sec-Fetch-Site: cross-site']);
		$this->ok($response->status === 303 && !str_contains($response->location, 'user_cancelled_authorize'), "{$response->status} {$response->location}");
		$body = WebServer::request($response->location, $browser)->body;
		$this->ok(str_contains($body, lang('sociallogin.msg_apple_access_denied')), '취소했다고 안내한다');
		$this->same([['auth_request', 'apple', null, null], ['login', 'apple', 'cancel', 'user_cancelled_authorize']], Fixture::logs());
	}

	/** Apple 서버는 쿠키와 CSRF 토큰 없이 JSON을 보낸다. */
	public function testAppleNotificationEndpoint(): void
	{
		$url = Service::getUrlsToRegister('apple')['Server-to-Server Notification Endpoint'];
		$this->ok(str_contains($url, 'procSocialloginAppleNotification'), $url);
		$cookies = [];
		$response = WebServer::request($url, $cookies, '{"payload":"x"}', ['Content-Type: application/json']);
		// 요청이 막히지 않고 액션까지 전달되면, 서명이 잘못된 알림이므로 오류 메시지 없이 400으로 응답한다
		$this->same([400, 0], [$response->status, json_decode($response->body)->error ?? null], $response->body);
	}

	/** 화면이 PHP 버전에 관계없이 오류 없이 표시되는가 */
	public function testScreensRender(): void
	{
		$cookies = [];
		foreach (['modern', 'default'] as $skin)
		{
			Fixture::memberConfig(['agreements' => Fixture::agreements()]);
			Fixture::config(['skin' => $skin, 'oidc_providers' => ['oidc' => Idp::provider(['issuer' => self::$_idp, 'name' => '<b>이름</b>'])]]);
			$cookies = [];
			$this->_user('user-' . $skin);
			$response = $this->_login($cookies);
			$this->ok(str_contains($response->location, 'dispSocialloginMemberAgreement'), "{$skin}: 약관 화면으로 이동 — {$response->location}");
			$body = $this->_get('dispSocialloginMemberAgreement', $cookies)->body;
			$this->ok(str_contains($body, '이용약관') && !str_contains($body, '예전 약관'), "{$skin}: 약관 화면");
			$this->_post('procSocialloginMemberAgreement', $cookies, ['accept_agreement' => [1 => 'Y']]);
			$body = $this->_get('dispSocialloginMemberSignup', $cookies)->body;
			$this->ok(str_contains($body, 'procSocialloginMemberSignup'), "{$skin}: 가입 화면");
			$this->_post('procSocialloginMemberSignup', $cookies, ['nick_name' => 'nick' . $skin]);
			$this->same(1, Fixture::count('member', 'nick_name = ?', ['nick' . $skin]), "{$skin}: 가입");
			$body = $this->_get('dispSocialloginSnsManage', $cookies)->body;
			$this->ok(str_contains($body, '&lt;b&gt;') && !str_contains($body, '<b>이름</b>'), "{$skin}: 제공자 이름을 이스케이프한다");
		}

		Fixture::memberConfig();
		$cookies = $this->_adminCookies();
		DB::getInstance()->query("UPDATE `sociallogin` SET name = '<script>alert(1)</script>' WHERE service_id = 'admin-sns'");
		foreach (['Dashboard' => [], 'SettingApi' => [], 'ServiceForm' => ['service' => 'google'], 'ServiceTest' => ['service' => 'google'], 'Setting' => [], 'LogRecord' => [], 'SnsList' => [], 'Migration' => []] as $name => $vars)
		{
			$response = $this->_get('dispSocialloginAdmin' . $name, $cookies, ['module' => 'admin'] + $vars);
			$this->ok($response->status === 200 && str_contains($response->body, 'sla-tabs'), "관리자 {$name}: {$response->status}");
			$this->ok(!str_contains($response->body, '<script>alert(1)') && !str_contains($response->body, '<b>이름</b>'), "관리자 {$name}: 외부 값을 이스케이프한다");
			$this->same(in_array($name, ['Dashboard', 'SettingApi', 'Setting'], true), str_contains($response->body, 'data-setup-guide'), "관리자 {$name}: 설치 가이드");
			$this->same(in_array($name, ['Dashboard', 'SettingApi', 'Setting'], true), str_contains($response->body, 'sla-guide-reopen'), "관리자 {$name}: 설치 가이드를 다시 표시하는 버튼");
			$this->ok(str_contains($response->body, '<a href="' . Service::MANUAL_INDEX_URL . '" target="_blank" rel="noopener noreferrer">사용 설명서</a>'), "관리자 {$name}: 상단 탭의 사용 설명서 링크");
		}
		$this->ok(!str_contains($this->_get('dispSocialloginAdminSnsList', $cookies, ['module' => 'admin'])->body, '메일 전달 꺼짐'), '메일 전달이 켜진 회원');
		DB::getInstance()->query("UPDATE `sociallogin` SET email_forwarding = 'N' WHERE service_id = 'admin-sns'");
		$this->ok(str_contains($this->_get('dispSocialloginAdminSnsList', $cookies, ['module' => 'admin'])->body, '메일 전달 꺼짐'), '메일 전달이 꺼진 회원');

		DB::getInstance()->query("INSERT INTO `sociallogin_logs` (category, service, result, error_code, content, ipaddress, regdate) VALUES ('login', 'naver', 'cancel', '<b>code</b>', '취소 기록', '127.0.0.1', '2020-01-02 03:04:05')");
		$body = $this->_get('dispSocialloginAdminLogRecord', $cookies, ['module' => 'admin', 'search_service' => 'naver', 'search_result' => 'cancel'])->body;
		$this->ok(preg_match('!<option value="naver"[^>]*selected!', $body) && preg_match('!<option value="cancel"[^>]*selected!', $body), '서비스와 결과 검색 조건을 표시한다');
		$this->ok(str_contains($body, '<span class="sla-badge is-neutral">취소</span>') && str_contains($body, '&lt;b&gt;code&lt;/b&gt;') && str_contains($body, '취소 기록') && str_contains($body, '<td>2020-01-02 03:04:05</td>'), '비회원의 기록과 오류 코드를 이스케이프하여 표시한다');

		// 목록의 회원과 서비스를 눌러 조회하면 검색창에도 조건이 표시되어야 한다
		$body = $this->_get('dispSocialloginAdminSnsList', $cookies, ['module' => 'admin', 'service' => 'oidc', 'search_target' => 'member_srl', 'search_keyword' => '4321'])->body;
		$this->ok(preg_match('!<option value="oidc"[^>]*selected!', $body) && preg_match('!<option value="member_srl"[^>]*selected[^>]*>회원번호<!', $body) && preg_match('!name="search_keyword"[^>]*value="4321"!', $body), '검색 조건을 검색창에 표시한다');
		$body = $this->_get('dispSocialloginAdminServiceForm', $cookies, ['module' => 'admin', 'service' => 'apple'])->body;
		$this->ok(str_contains($body, 'name="app_id"') && str_contains($body, 'procSocialloginAppleNotification'), 'Apple 알림 주소와 App ID 입력란');
		$response = $this->_get('dispSocialloginAdminServiceForm', $cookies, ['module' => 'admin', 'service' => 'oidc']);
		$this->ok($response->status === 200 && !str_contains($response->body, 'secret-1'), 'OpenID Connect 시크릿을 화면에 표시하지 않는다');
	}

	/** 설치 가이드의 코드는 관리자 화면에서 실행되지 않고, 복사했을 때 템플릿에 바로 붙여넣을 수 있어야 한다. */
	public function testSetupGuideScreen(): void
	{
		$admin = $this->_adminCookies();
		Fixture::config(['hide_setup_guide' => 'N', 'oidc_providers' => ['oidc' => Idp::provider(['issuer' => self::$_idp])]]);
		$body = $this->_get('dispSocialloginAdminSettingApi', $admin, ['module' => 'admin'])->body;
		foreach ([
			'blade' => "@if (!\$this->user->isMember() && class_exists('Rhymix\\Modules\\Sociallogin\\Api\\SocialLogin'))\n    {!! \\Rhymix\\Modules\\Sociallogin\\Api\\SocialLogin::getButtons() !!}\n@endif",
			'xe' => "<!--@if(!\$this->user->isMember() && class_exists('Rhymix\\Modules\\Sociallogin\\Api\\SocialLogin'))-->\n    {\\Rhymix\\Modules\\Sociallogin\\Api\\SocialLogin::getButtons()|noescape}\n<!--@endif-->",
		] as $name => $code)
		{
			preg_match('!<textarea id="guide_code_' . $name . '"[^>]*>\n?(.*?)</textarea>!s', $body, $matches);
			$this->same($code, html_entity_decode($matches[1] ?? '', ENT_QUOTES), $name);
		}

		$this->ok(preg_match('!<details class="sla-details">.*?<a href="([^"]*)"[^>]*>직접 디자인 방법 보기</a>.*?</details>!s', $body, $matches) === 1, '직접 디자인 방법 보기 링크');
		$this->same(Service::MANUAL_LAYOUT_URL . '#방법-2-직접-디자인하기', html_entity_decode($matches[1] ?? ''));

		$this->ok(preg_match('#<dialog class="sla-spotlight"(?![^>]*\sopen)[^>]*>#', $body) === 1, '설치 안내와 사용 설명서의 위치 안내는 처음에 닫혀 있다');
		$this->same(1, preg_match_all('!<form[^>]*data-guide-spotlight="Y"[^>]*>.*?</form>!s', $body, $matches), '설치 안내와 사용 설명서의 위치는 설치를 완료했을 때만 안내한다');
		$this->ok(str_contains($matches[0][0] ?? '', '설치 완료 · 닫기'), '설치 완료 버튼에서 안내한다');

		$this->ok(preg_match('!<input[^>]*id="guide_login_url"[^>]*value="(http://localhost/[^"]*)"!', $body, $matches) === 1, '로그인 화면의 전체 주소');
		$guest = [];
		$this->ok(str_contains(WebServer::request(html_entity_decode($matches[1]), $guest)->body, 'procMemberLogin'), '로그아웃 상태에서 로그인 화면이 열린다');

		$this->ok(preg_match('!<a href="([^"]*act=dispLayoutAdminInstalledList)"[^>]*>레이아웃 설정</a>!', $body, $matches) === 1, '레이아웃 설정 링크');
		$this->same(200, WebServer::request('http://localhost' . html_entity_decode($matches[1]), $admin)->status, '레이아웃 설정 화면이 열린다');

		// 단계를 완료하면 다음 단계가 열리고, 이전 단계로 돌아가면 완료 표시가 취소된다
		$state = function() use (&$admin) {
			$body = $this->_get('dispSocialloginAdminSetting', $admin, ['module' => 'admin'])->body;
			preg_match('!id="guide_tab_(\w+)"[^>]*aria-selected="true"!', $body, $matches);
			preg_match_all('!id="guide_tab_(\w+)"[^>]*class="is-done"!', $body, $done);
			return [$matches[1] ?? null, array_values(array_diff($done[1], ['register']))];
		};
		$this->ok(!str_contains($body, '완료 취소') && !str_contains($body, 'data-guide-done-state'), '완료 취소 버튼 대신 이전 단계 버튼을 사용한다');
		preg_match_all('!<div class="sla-links" data-guide-step-actions="(\w+)">(.*?)</div>!s', $body, $actions);
		$actions = array_combine($actions[1], $actions[2]);
		$this->same(['test', 'buttons', 'launch'], array_keys($actions));
		$this->ok(preg_match('!<button type="button"[^>]*data-guide-prev="register">이전 단계</button>!', $actions['test']) === 1, '2단계: 이전 단계');
		foreach ([['test', 'test', 'Y', 'buttons', '테스트 성공했어요'], ['buttons', 'test', 'N', 'test', '이전 단계'], ['buttons', 'buttons', 'Y', 'launch', '로그인 버튼이 잘 보여요'], ['launch', 'buttons', 'N', 'buttons', '이전 단계']] as [$name, $step, $done, $target, $label])
		{
			$this->ok(preg_match('#<form[^>]*data-guide-complete="' . $step . '" data-target-step="' . $target . '">(?:(?!</form>).)*name="step" value="' . $step . '"(?:(?!</form>).)*name="done" value="' . $done . '"(?:(?!</form>).)*>' . $label . '</button>#s', $actions[$name]) === 1, "{$name}: {$label}");
		}

		$this->same(['test', []], $state());
		$response = $this->_post('procSocialloginAdminCompleteSetupStep', $admin, ['step' => 'test', 'done' => 'Y', 'return_act' => 'dispSocialloginAdminSetting']);
		$this->ok(str_ends_with($response->location, 'act=dispSocialloginAdminSetting'), "폼으로 전송하면 원래 화면으로 이동: {$response->status} {$response->location}");
		$this->same(['buttons', ['test']], $state());
		foreach ([['buttons', 'Y', 'launch', ['test', 'buttons']], ['buttons', 'N', 'buttons', ['test']], ['test', 'N', 'test', []], ['test', 'Y', 'buttons', ['test']], ['buttons', 'Y', 'launch', ['test', 'buttons']], ['test', 'N', 'test', []]] as [$step, $done, $expected, $done_steps])
		{
			$response = json_decode($this->_post('procSocialloginAdminCompleteSetupStep', $admin, ['step' => $step, 'done' => $done], ['Origin: http://localhost', 'Sec-Fetch-Site: same-origin', 'X-AJAX-Compat: JSON'])->body);
			$this->same([0, $step, $done === 'Y', $done_steps], [$response->error ?? null, $response->step ?? null, $response->done ?? null, $response->done_steps ?? null]);
			$this->same([$expected, $done_steps], $state(), "새로고침: {$step} {$done}");
		}

		$hidden = function(string $act) use (&$admin) {
			$body = $this->_get($act, $admin, ['module' => 'admin'])->body;
			$is_hidden = preg_match('!class="sla-card sla-guide"[^>]*\shidden!', $body) === 1;
			$this->same(!$is_hidden, preg_match('!class="sla-guide-reopen"[^>]*\shidden!', $body) === 1, "{$act}: 가이드를 숨겼을 때만 다시 표시하는 버튼이 보인다");
			return $is_hidden;
		};
		$this->same(false, $hidden('dispSocialloginAdminSetting'));
		$response = $this->_post('procSocialloginAdminToggleSetupGuide', $admin, ['hide' => 'Y', 'return_act' => 'dispSocialloginAdminSetting']);
		$this->ok(str_contains($response->location, 'act=dispSocialloginAdminSetting') && !str_contains($response->location, 'SettingApi'), "폼으로 전송하면 원래 화면으로 이동: {$response->status} {$response->location}");
		$this->same([true, true], [$hidden('dispSocialloginAdminSetting'), $hidden('dispSocialloginAdminSettingApi')]);

		$response = $this->_post('procSocialloginAdminToggleSetupGuide', $admin, ['hide' => 'N'], ['Origin: http://localhost', 'Sec-Fetch-Site: same-origin', 'X-AJAX-Compat: JSON']);
		$this->same(false, json_decode($response->body)->hidden ?? null, $response->body);
		$this->same(false, $hidden('dispSocialloginAdminSettingApi'));
	}

	/** 인증 수단에 따라 가입 화면의 입력란과 관리자 화면의 스위치가 달라지는가 */
	public function testVerificationScreens(): void
	{
		foreach ([['modern', 'Y', 'Y'], ['modern', 'N', 'Y'], ['default', 'Y', 'Y'], ['default', 'N', 'Y'], ['modern', 'N', 'N']] as [$skin, $email, $phone])
		{
			$label = "{$skin}, 이메일 {$email}, 문자 {$phone}";
			Fixture::memberConfig(['enable_confirm' => $email, 'phone_number_verify_by_sms' => $phone, 'phone_number_default_country' => 'KOR'], ['phone_number']);
			Fixture::config(['skin' => $skin, 'use_for_phone_auth' => 'Y', 'verify_unverified_email' => $email, 'oidc_providers' => ['oidc' => Idp::provider(['issuer' => self::$_idp, 'require_verified_email' => 'N'])]]);
			file_put_contents(self::$_dir . '/user.json', json_encode(['sub' => 'user-1', 'name' => 'user-1', 'email' => 'user-1@test.invalid', 'email_verified' => false]));
			$cookies = [];
			$this->_login($cookies);
			$body = $this->_get('dispSocialloginMemberSignup', $cookies)->body;
			$this->same([$email === 'Y', $phone === 'Y'], [str_contains($body, 'data-email-code-send'), str_contains($body, 'data-phone-code-send')], $label);

			$cookies = $this->_adminCookies();
			$body = $this->_get('dispSocialloginAdminSetting', $cookies, ['module' => 'admin'])->body;
			foreach ([['verify_unverified_email', 'dispMemberAdminConfig', $email], ['use_for_phone_auth', 'dispMemberAdminSignUpConfig', $phone]] as [$name, $act, $enabled])
			{
				$this->same($enabled !== 'Y', preg_match('~<input[^>]*name="' . $name . '"[^>]*\sdisabled~', $body) === 1, "{$label}: {$name} 스위치");
				$this->same($enabled !== 'Y', preg_match('~<strong>[^\n]*<a href="[^"]*' . $act . '" target="_blank"~', $body) === 1, "{$label}: {$name} 회원 설정 링크");
			}
			Fixture::cleanUp();
		}
	}
}
