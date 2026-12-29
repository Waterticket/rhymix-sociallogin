<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Unit;

use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Drivers\Google;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * Google, 네이버, 카카오, X 드라이버. SNS가 어떤 응답을 보내도 예외나 잘못된 로그인으로 이어지지 않아야 한다.
 */
class DriverTest extends TestCase
{
	protected const TOKEN_URLS = [
		'google' => 'https://oauth2.googleapis.com/token',
		'naver' => 'https://nid.naver.com/oauth2.0/token',
		'kakao' => 'https://kauth.kakao.com/oauth/token',
		'twitter' => 'https://api.x.com/2/oauth2/token',
	];

	protected const PROFILE_URLS = [
		'google' => ['GET', Google::GOOGLE_USERINFO_URI],
		'naver' => ['GET', 'https://openapi.naver.com/v1/nid/me'],
		'kakao' => ['POST', 'https://kapi.kakao.com/v2/user/me'],
		'twitter' => ['GET', 'https://api.x.com/2/users/me'],
	];

	protected function _callback(array $vars): void
	{
		Fixture::newRequest($vars);
	}

	/** 토큰을 받은 상태에서 프로필 응답을 처리한다. */
	protected function _profile(string $service, ...$responses)
	{
		Base::setDriverAuthData($service, 'token', ['access' => 'access-1', 'refresh' => 'refresh-1']);
		unset($_SESSION['sociallogin_driver_auth'][$service]->profile);
		if ($service === 'kakao')
		{
			MockHttp::on('POST', 'https://kapi.kakao.com/v1/user/signup', []);
		}
		MockHttp::on(self::PROFILE_URLS[$service][0], self::PROFILE_URLS[$service][1], ...$responses);
		return Base::getDriver($service)->getSNSUserInfo();
	}

	protected function _data(string $service): array
	{
		return Base::getDriverAuthData($service)->profile;
	}

	public function testAuthUrl(): void
	{
		foreach (['google' => 'https://accounts.google.com/', 'naver' => 'https://nid.naver.com/', 'kakao' => 'https://kauth.kakao.com/', 'twitter' => 'https://x.com/'] as $service => $host)
		{
			Fixture::startAuth($service);
			$url = Base::getDriver($service)->createAuthUrl();
			parse_str(parse_url($url, PHP_URL_QUERY), $query);
			$this->ok(str_starts_with($url, $host), "{$service}: {$url}");
			$this->same(['code', 'state-1'], [$query['response_type'], $query['state']], $service);
			$this->ok(!str_contains($url, '-secret'), "{$service}: 시크릿이 주소에 들어가면 안 된다");

			if (isset($query['code_challenge']))
			{
				$verifier = $_SESSION['sociallogin_auth']['code_verifier'];
				$this->ok($verifier !== 'verifier-1' && strlen($verifier) >= 43 && !str_contains($url, $verifier), "{$service}: PKCE 원본은 세션에만 둔다");
				$this->same(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $query['code_challenge']);
			}
		}
	}

	/** state가 다르면 다른 사람의 인증 결과이므로 토큰을 요청하지도 않아야 한다. */
	public function testForgedCallbackIsRejectedBeforeRequest(): void
	{
		foreach (array_keys(self::TOKEN_URLS) as $service)
		{
			foreach (['다른 state' => ['code' => 'c', 'state' => 'other'], 'state 없음' => ['code' => 'c'], 'state 배열' => ['code' => 'c', 'state' => ['state-1']], 'code 없음' => ['state' => 'state-1']] as $label => $vars)
			{
				Fixture::startAuth($service);
				$this->_callback($vars);
				$this->rejects(fn() => Base::getDriver($service)->authenticate(), 'msg_invalid_request', "{$service} {$label}");
			}
		}
		$this->same(0, count(MockHttp::$requests));
	}

	public function testAuthenticateStoresToken(): void
	{
		foreach (self::TOKEN_URLS as $service => $url)
		{
			Fixture::startAuth($service);
			$this->_callback(['code' => 'code-1', 'state' => 'state-1']);
			MockHttp::on('POST', $url, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1']);
			$this->ok(Base::getDriver($service)->authenticate()->toBool(), "{$service}: 성공해야 한다");
			// X는 로그인에만 사용하므로 새로고침 토큰을 보관하지 않는다
			$this->same(['access' => 'access-1', 'refresh' => $service === 'twitter' ? '' : 'refresh-1'], Base::getDriverAuthData($service)->token, $service);

			$request = MockHttp::sent($url)[0];
			$this->same(['code-1', 'authorization_code'], [$request->body['code'], $request->body['grant_type']], $service);
			$this->same(in_array($service, ['kakao', 'twitter'], true) ? 'verifier-1' : null, $request->body['code_verifier'] ?? null, "{$service}: PKCE");
			$this->ok($request->timeout > 0 && $request->timeout <= 5, "{$service}: 응답이 없으면 오래 기다리지 않는다");
		}
		$this->same('Basic ' . base64_encode('x-id:x-secret'), MockHttp::sent(self::TOKEN_URLS['twitter'])[0]->authorization);
	}

	public function testTokenFailures(): void
	{
		foreach (self::TOKEN_URLS as $service => $url)
		{
			foreach (['연결 실패' => null, '서버 오류' => MockHttp::response(500, '<html>'), '빈 응답' => MockHttp::response(200, ''), 'JSON이 아님' => MockHttp::response(200, 'x'),
				'문자열 JSON' => MockHttp::response(200, '"x"'), '빈 토큰' => ['access_token' => ''], '오류' => MockHttp::response(400, ['error' => 'invalid_grant'])] as $label => $response)
			{
				Fixture::startAuth($service);
				$this->_callback(['code' => 'code-1', 'state' => 'state-1']);
				MockHttp::on('POST', $url, $response);
				$this->rejects(fn() => Base::getDriver($service)->authenticate(), null, "{$service} {$label}");
				$this->same(null, Base::getDriverAuthData($service), "{$service} {$label}: 토큰을 저장하지 않는다");
			}
		}
	}

	public function testUserCancelledOrProviderError(): void
	{
		foreach (['google' => 'msg_google_access_denied', 'naver' => 'msg_naver_access_denied', 'kakao' => 'msg_kakao_access_denied', 'twitter' => 'msg_twitter_access_denied'] as $service => $message)
		{
			Fixture::startAuth($service);
			$this->_callback(['state' => 'state-1', 'error' => 'access_denied']);
			$this->rejects(fn() => Base::getDriver($service)->authenticate(), $message, $service);

			$this->_callback(['state' => 'state-1', 'error' => '<script>alert(1)</script>']);
			$this->ok(!str_contains($this->rejects(fn() => Base::getDriver($service)->authenticate()), '<'), "{$service}: 오류 코드의 특수문자를 제거한다");
		}
		$this->same(0, count(MockHttp::$requests));
	}

	public function testProfileFailures(): void
	{
		foreach (array_keys(self::PROFILE_URLS) as $service)
		{
			foreach (['연결 실패' => null, '권한 없음' => MockHttp::response(401, ['error' => 'x']), 'JSON이 아님' => MockHttp::response(200, '<html>'), '고유 ID 없음' => ['response' => []]] as $label => $response)
			{
				$this->rejects(fn() => $this->_profile($service, $response), null, "{$service} {$label}");
				$this->ok(empty(Base::getDriverAuthData($service)->profile['sns_id']), "{$service} {$label}: 프로필을 저장하지 않는다");
			}
			Base::setDriverAuthData($service, 'token', ['access' => '', 'refresh' => '']);
			$before = count(MockHttp::$requests);
			$this->rejects(fn() => Base::getDriver($service)->getSNSUserInfo(), 'msg_errer_api_connect', "{$service} 토큰 없음");
			$this->same($before, count(MockHttp::$requests), "{$service}: 토큰이 없으면 요청하지 않는다");
		}
	}

	/** 선택 항목을 동의하지 않은 회원도 경고 없이 가입할 수 있어야 한다. */
	public function testMinimalProfile(): void
	{
		$responses = [
			'google' => [['sub' => 'id-1'], 'Google User'],
			'naver' => [['response' => ['id' => 'id-1']], 'Naver User'],
			'kakao' => [['id' => 'id-1'], 'Kakao User'],
			'twitter' => [['data' => ['id' => 'id-1', 'name' => '이름', 'username' => 'user']], '이름'],
		];
		foreach ($responses as $service => [$response, $name])
		{
			$this->ok($this->_profile($service, $response)->toBool(), $service);
			$this->same(['id-1', $name, null], [$this->_data($service)['sns_id'], $this->_data($service)['user_name'], $this->_data($service)['email_address'] ?? null], $service);
			$driver = Base::getDriver($service);
			$this->same('', $driver->getProfileImage(), "{$service}: 이미지 없음");
			$this->same([], array_filter((array)$driver->getProfileExtend()), "{$service}: 추가 정보 없음");
			if ($service !== 'naver')
			{
				$this->same(false, $driver->isEmailVerified(), "{$service}: 이메일이 없으면 인증된 것이 아니다");
			}
		}
	}

	public function testGoogleEmailVerification(): void
	{
		foreach ([[true, true], ['true', true], [false, false], ['false', false], [1, false], [null, false]] as [$value, $expected])
		{
			$this->_profile('google', ['sub' => 'id-1', 'email' => 'a@test.invalid', 'email_verified' => $value]);
			$this->same($expected, Base::getDriver('google')->isEmailVerified(), 'email_verified=' . json_encode($value));
		}
	}

	/** 카카오에서 인증하지 않은 이메일은 다른 사람의 주소일 수 있으므로 사용하지 않는다. */
	public function testKakaoIgnoresUnverifiedEmail(): void
	{
		foreach ([[true, true, 'a@test.invalid'], [true, false, null], [false, true, null], ['true', 'true', null], [null, null, null]] as [$valid, $verified, $expected])
		{
			$this->_profile('kakao', ['id' => 1, 'kakao_account' => ['email' => 'a@test.invalid', 'is_email_valid' => $valid, 'is_email_verified' => $verified]]);
			$this->same($expected, $this->_data('kakao')['email_address'] ?? null, json_encode([$valid, $verified]));
			$this->same($expected !== null, Base::getDriver('kakao')->isEmailVerified());
		}
	}

	public function testKakaoBirthday(): void
	{
		foreach ([
			['19900102', ['birthyear' => '1990', 'birthday' => '0102', 'birthday_type' => 'SOLAR']],
			['', ['birthyear' => '1990', 'birthday' => '0102', 'birthday_type' => 'LUNAR']],
			['', ['birthday' => '0102']],
			['', ['birthyear' => '1990']],
		] as [$expected, $account])
		{
			$this->_profile('kakao', ['id' => 1, 'kakao_account' => $account]);
			$this->same($expected, Base::getDriver('kakao')->getProfileExtend()->birthday ?? '', json_encode($account));
		}
	}

	public function testKakaoNameGenderAge(): void
	{
		foreach ([
			[['홍길동', lang('sociallogin.sns_gender_female'), '30대'], ['name' => '홍길동', 'gender' => 'female', 'age_range' => '30~39']],
			[['', lang('sociallogin.sns_gender_male'), '10대'], ['gender' => 'male', 'age_range' => '15~19']],
			[['', '', '90대'], ['age_range' => '90~']],
			[['', '', ''], ['gender' => 'x', 'age_range' => '1~9']],
			[['', '', ''], []],
		] as [$expected, $account])
		{
			$this->_profile('kakao', ['id' => 1, 'kakao_account' => $account + ['profile' => ['nickname' => '별명']]]);
			$extend = Base::getDriver('kakao')->getProfileExtend();
			$this->same($expected, [$extend->user_name, $extend->gender, $extend->age], json_encode($account));
			$this->same('별명', $this->_data('kakao')['user_name'], '실명을 닉네임으로 사용하지 않는다');
		}
	}

	public function testKakaoPhoneNumber(): void
	{
		$this->_profile('kakao', ['id' => 1, 'kakao_account' => ['phone_number' => '+82 10-2345-6789', 'ci' => 'ci-1']]);
		$this->same('+82 10-2345-6789', Base::getDriver('kakao')->getProfileExtend()->phone_number);
		$this->ok(!isset($this->_data('kakao')['etc']['kakao_account']['ci']), '사용하지 않는 개인정보는 보관하지 않는다');
	}

	/** 카카오의 토큰 파기는 앱 연결까지 끊으므로, 일시적인 조회 실패로 파기하면 기존 회원이 피해를 본다. */
	public function testKakaoTemporaryFailureKeepsConnection(): void
	{
		$this->rejects(fn() => $this->_profile('kakao', null), 'msg_errer_api_connect');
		$this->same('', Base::getDriverAuthData('kakao')->token['access']);

		$this->ok($this->_profile('kakao', ['msg' => 'NotRegisteredUserException'], ['id' => 7])->toBool(), '앱 가입 후 다시 조회한다');
		$this->same(7, $this->_data('kakao')['sns_id']);
	}

	public function testKakaoSecretIsOptional(): void
	{
		foreach (['kakao-secret', ''] as $secret)
		{
			Fixture::config(['kakao_client_secret' => $secret]);
			$this->same(true, Base::getDriver('kakao')->isConfigured());
			MockHttp::on('POST', self::TOKEN_URLS['kakao'], ['access_token' => 'new']);
			$this->same(['access' => 'new', 'refresh' => ''], Base::getDriver('kakao')->refreshToken('refresh-1'));
			$this->same($secret === '' ? null : $secret, end(MockHttp::$requests)->body['client_secret'] ?? null);
		}
	}

	public function testNaverNameAndExtraInfo(): void
	{
		foreach ([['닉네임', ['nickname' => '닉네임', 'name' => '홍길동']], ['닉*', ['nickname' => '닉*', 'name' => '홍길동']], ['Naver User', ['name' => '홍길동']], ['닉*', ['nickname' => '닉*']]] as [$expected, $profile])
		{
			$this->_profile('naver', ['response' => ['id' => 'n'] + $profile]);
			$this->same([$expected, $profile['name'] ?? ''], [$this->_data('naver')['user_name'], Base::getDriver('naver')->getProfileExtend()->user_name], json_encode($profile, JSON_UNESCAPED_UNICODE));
		}

		$this->_profile('naver', ['response' => ['id' => 'n', 'birthyear' => '1990', 'birthday' => '01-02', 'gender' => 'F', 'age' => '30-39', 'profile_image' => 'https://phinf.pstatic.net/a.jpg?type=s80', 'mobile' => '010-2345-6789', 'mobile_e164' => '+821023456789']]);
		$driver = Base::getDriver('naver');
		$extend = $driver->getProfileExtend();
		$this->same(['19900102', lang('sociallogin.sns_gender_female'), '30대', '010-2345-6789'], [$extend->birthday, $extend->gender, $extend->age, $extend->phone_number]);
		$this->same('https://phinf.pstatic.net/a.jpg', $driver->getProfileImage());
		$this->ok(!isset($this->_data('naver')['etc']['mobile_e164']), '사용하지 않는 개인정보는 보관하지 않는다');

		$this->_profile('naver', ['response' => ['id' => 'n', 'birthday' => '01-02', 'gender' => 'U', 'age' => '-']]);
		$this->same([], array_filter((array)Base::getDriver('naver')->getProfileExtend()), '출생연도가 없거나 알 수 없는 값은 입력하지 않는다');
	}

	public function testTwitterProfile(): void
	{
		$this->_profile('twitter', ['data' => ['id' => '9', 'name' => '이름', 'username' => 'user', 'confirmed_email' => 'a@test.invalid', 'description' => '소개',
			'profile_image_url' => 'https://pbs.twimg.com/a_normal.jpg', 'entities' => ['url' => ['urls' => [['expanded_url' => 'https://home.test']]]]]]);
		$driver = Base::getDriver('twitter');
		$this->same(['a@test.invalid', 'https://x.com/user'], [$this->_data('twitter')['email_address'], $this->_data('twitter')['url']]);
		$this->same(['소개', 'https://home.test'], [$driver->getProfileExtend()->signature, $driver->getProfileExtend()->homepage]);
		$this->same('https://pbs.twimg.com/a.jpg', $driver->getProfileImage());
		$this->same(true, $driver->isEmailVerified());
	}

	public function testTwitterSuspendedAccountAndFollowers(): void
	{
		$this->rejects(fn() => $this->_profile('twitter', MockHttp::response(403, ['errors' => [['type' => 'https://api.x.com/2/problems/user-suspended']]])), 'msg_sns_suspended_account');
		$this->ok(!str_contains($this->rejects(fn() => $this->_profile('twitter', MockHttp::response(429, ['title' => 'x', 'type' => 'about:blank', 'status' => 429]))), lang('sociallogin.msg_sns_suspended_account')), '사용량 초과를 정지된 계정으로 안내하지 않는다');

		$profile = ['data' => ['id' => '9', 'name' => '이름', 'username' => 'user', 'public_metrics' => ['followers_count' => 9]]];
		Fixture::config(['sns_suspended_account' => 'Y']);
		MockHttp::on('GET', 'https://api.x.com/2/users/9', MockHttp::response(200, ['errors' => [['detail' => 'User has been suspended: [9].']]]));
		$this->rejects(fn() => $this->_profile('twitter', $profile), 'msg_sns_suspended_account');

		MockHttp::on('POST', 'https://api.x.com/2/oauth2/revoke', []);
		foreach ([[10, false], [9, true], [0, true]] as [$limit, $allowed])
		{
			Fixture::config(['sns_follower_count' => $limit]);
			$this->same($allowed, $this->_profile('twitter', $profile)->toBool(), "팔로워 9명, 제한 {$limit}명");
		}
		$this->same(1, count(MockHttp::sent('https://api.x.com/2/oauth2/revoke')), '거부한 계정의 토큰은 파기한다');
	}

	public function testCredentialCheck(): void
	{
		foreach ([
			['google', 'valid', 400, ['error' => 'invalid_grant']],
			['google', 'invalid', 401, ['error' => 'invalid_client']],
			['kakao', 'valid', 400, ['error' => 'invalid_grant', 'error_code' => 'KOE320']],
			['kakao', 'invalid', 401, ['error' => 'invalid_client', 'error_code' => 'KOE101']],
			['naver', 'valid', 200, ['error' => 'invalid_request', 'error_description' => 'invalid refresh_token']],
			['naver', 'invalid', 200, ['error' => 'invalid_request', 'error_description' => 'wrong client id / client secret pair']],
			['twitter', 'valid', 400, ['error' => 'invalid_request', 'error_description' => 'Value passed for the authorization code was invalid.']],
			['twitter', 'invalid', 401, ['error' => 'unauthorized_client', 'error_description' => 'Missing valid authorization header']],
			['google', 'unknown', 503, ''],
			['kakao', 'unknown', 200, []],
		] as [$service, $expected, $status, $body])
		{
			MockHttp::on('POST', self::TOKEN_URLS[$service], MockHttp::response($status, $body));
			$this->same($expected, Base::getDriver($service)->checkCredentials(), $service . ' ' . json_encode($body));
		}
		foreach (self::TOKEN_URLS as $service => $url)
		{
			MockHttp::on('POST', $url, null);
			$this->same(['unknown', 'connection error'], [Base::getDriver($service)->checkCredentials(), Base::getDriver($service)->getLastError()], "{$service}: 연결 실패를 키 오류로 판단하지 않는다");
		}
	}

	public function testRevokeAndRefresh(): void
	{
		foreach (array_keys(self::TOKEN_URLS) as $service)
		{
			Base::setDriverAuthData($service, 'token', ['access' => 'my-token', 'refresh' => 'my-refresh']);
			Base::getDriver($service)->revokeToken('');
			$this->same([], Base::getDriver($service)->refreshToken(''), $service);
		}
		Base::getDriver('twitter')->revokeToken('{"oauth_token":"1.0a"}');
		$this->same(0, count(MockHttp::$requests), '파기할 토큰을 받지 않았으면 현재 세션의 토큰을 대신 파기하지 않는다');

		foreach (['google' => 'https://oauth2.googleapis.com/revoke', 'naver' => 'https://nid.naver.com/oauth2.0/revoke', 'kakao' => 'https://kapi.kakao.com/v1/user/unlink', 'twitter' => 'https://api.x.com/2/oauth2/revoke'] as $service => $url)
		{
			MockHttp::on('POST', $url, null);
			Base::getDriver($service)->revokeToken('token-1');
			$request = MockHttp::sent($url)[0];
			$this->same('token-1', $request->body['token'] ?? substr($request->authorization, 7), "{$service}: 연결에 실패해도 예외가 발생하지 않는다");
		}

		foreach (['google', 'naver', 'kakao'] as $service)
		{
			MockHttp::on('POST', self::TOKEN_URLS[$service], null, ['access_token' => 'new']);
			$this->same('', strval(Base::getDriver($service)->refreshToken('refresh-1')['access'] ?? ''), "{$service}: 새로고침 실패");
			$this->same('new', Base::getDriver($service)->refreshToken('refresh-1')['access'], $service);
		}
	}

	/** 사용자의 취소와 SNS의 오류를 모든 서비스에서 같은 방법으로 구분한다. */
	public function testLogResult(): void
	{
		foreach (self::TOKEN_URLS as $service => $url)
		{
			$authenticate = function(array $vars) use ($service) {
				Fixture::startAuth($service);
				$this->_callback($vars);
				return Base::getDriver($service)->authenticate();
			};
			foreach ([
				['cancel', 'access_denied', ['state' => 'state-1', 'error' => 'access_denied']],
				['error', 'server_error', ['state' => 'state-1', 'error' => 'server_error']],
				['error', 'provider_error', ['state' => 'state-1', 'error' => '<script>alert(1)</script>']],
				['error', 'provider_error', ['state' => 'state-1', 'error' => str_repeat('a', 65)]],
				['error', 'provider_error', ['state' => 'state-1', 'error' => ['access_denied']]],
				['error', 'invalid_state', ['state' => 'other', 'error' => 'access_denied']],
				['error', 'invalid_state', ['error' => 'access_denied']],
				['error', 'invalid_request', ['state' => 'state-1']],
			] as [$result, $error_code, $vars])
			{
				$this->failsWith($result, $error_code, fn() => $authenticate($vars), $service . ' ' . json_encode($vars));
			}

			foreach ([['token_error', null], ['token_error', MockHttp::response(500, '<html>')], ['invalid_grant', MockHttp::response(400, ['error' => 'invalid_grant'])], ['token_error', MockHttp::response(400, ['error' => '잘못된 요청'])], ['token_error', ['access_token' => '']]] as [$error_code, $response])
			{
				MockHttp::on('POST', $url, $response);
				$this->failsWith('error', $error_code, fn() => $authenticate(['code' => 'c', 'state' => 'state-1']), "{$service} 토큰");
			}
			$this->failsWith('error', 'profile_error', fn() => $this->_profile($service, null), "{$service} 프로필");
		}

		MockHttp::on('POST', self::TOKEN_URLS['kakao'], MockHttp::response(400, ['error' => 'invalid_client', 'error_code' => 'KOE006']));
		Fixture::startAuth('kakao');
		$this->_callback(['code' => 'c', 'state' => 'state-1']);
		$this->failsWith('error', 'KOE006', fn() => Base::getDriver('kakao')->authenticate());
		$this->failsWith('error', 'invalid_token', fn() => $this->_profile('google', MockHttp::response(401, ['error' => 'invalid_token'])));
		$this->failsWith('error', 'msg_sns_suspended_account', fn() => $this->_profile('twitter', MockHttp::response(403, ['errors' => [['type' => 'https://api.x.com/2/problems/user-suspended']]])));
		$this->failsWith('error', '429', fn() => $this->_profile('twitter', MockHttp::response(429, ['title' => 'x', 'type' => 'about:blank', 'status' => 429])));
	}

	public function testNormalizeErrorCode(): void
	{
		foreach (['KOE006' => 'KOE006', 'sociallogin.msg_x' => 'msg_x', '' => 'unknown_error', '취소' => 'unknown_error', "a\n" => 'unknown_error', '<b>' => 'unknown_error', 'two words' => 'unknown_error'] as $code => $expected)
		{
			$this->same($expected, Base::normalizeErrorCode($code), json_encode($code));
		}
		$this->same('unknown_error', Base::normalizeErrorCode(['x']));
	}
}
