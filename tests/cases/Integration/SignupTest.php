<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * SNS로 가입. 코어의 회원 가입 처리까지 실제로 실행한다.
 */
class SignupTest extends TestCase
{
	protected function _signup(array $vars = [])
	{
		return Fixture::call('User', 'procSocialloginMemberSignup', $vars + ['nick_name' => '새회원']);
	}

	/** 가입 직전에 추가 입력이 필요한 상태로 멈추고, 회원이 만들어지지 않았는지 확인한다. */
	protected function _startsSignup(array $profile = []): void
	{
		$url = Fixture::google($profile)->getRedirectUrl();
		$this->ok(str_contains($url, 'dispSocialloginMemberSignup') || str_contains($url, 'dispSocialloginMemberAgreement'), "추가 입력 화면으로 이동해야 한다: {$url}");
		$this->same([0, 0], [Fixture::memberCount(), Fixture::count('sociallogin')], '가입 전');
	}

	public function testAutomaticSignup(): void
	{
		Fixture::google();
		$member = Fixture::rows("SELECT * FROM member WHERE is_admin <> 'Y'");
		$this->same([1, 'sns@test.invalid', '홍길동', 'APPROVED'], [count($member), $member[0]->email_address, $member[0]->nick_name, $member[0]->status]);

		$sns = Fixture::rows('SELECT * FROM sociallogin');
		$this->same([1, (int)$member[0]->member_srl, 'google', 'google-1'], [count($sns), (int)$sns[0]->member_srl, $sns[0]->service, $sns[0]->service_id]);
		$this->same([null, null, null, null], [$sns[0]->access_token, $sns[0]->refresh_token, $sns[0]->email, $sns[0]->profile_image], '사용하지 않는 정보와 토큰은 저장하지 않는다');

		$this->same((int)$member[0]->member_srl, Session::getMemberSrl(), '가입하면 로그인된다');
		foreach (['sociallogin_auth', 'sociallogin_driver_auth', 'sociallogin_access_data', 'tmp_sociallogin_input_add_info'] as $key)
		{
			$this->ok(!isset($_SESSION[$key]), "세션에 {$key}가 남으면 안 된다");
		}
		$this->same([['login', 'google', 'success', null]], Fixture::logs(), '인증 기록');
	}

	/** 가입하면서 세션을 비워도 보고 있던 메뉴로 돌아가야 한다. */
	public function testRedirectAfterSignup(): void
	{
		$redirect_url = Fixture::google()->getRedirectUrl();
		$this->ok(preg_match('~(?:mid=|/)board\b~', $redirect_url), "가입: {$redirect_url}");
		Fixture::login(null);
		$redirect_url = Fixture::google()->getRedirectUrl();
		$this->ok(preg_match('~(?:mid=|/)board\b~', $redirect_url), "로그인: {$redirect_url}");

		Fixture::memberConfig(['after_login_url' => 'https://site.test/welcome']);
		Fixture::login(null);
		$this->same('https://site.test/welcome', Fixture::google(['sub' => 'google-2', 'email' => 'second@test.invalid', 'name' => '김철수'])->getRedirectUrl(), '회원 설정의 주소가 우선한다');
	}

	/** 이메일과 프로필 이미지를 주지 않는 서비스 */
	public function testProfileWithoutEmail(): void
	{
		Fixture::startAuth('naver');
		MockHttp::on('POST', 'https://nid.naver.com/oauth2.0/token', ['access_token' => 'a', 'refresh_token' => 'r']);
		MockHttp::on('GET', 'https://openapi.naver.com/v1/nid/me', ['response' => ['id' => 'naver-1']]);
		$redirect_url = Fixture::call('Connect', 'procSocialloginCallback', ['service' => 'naver', 'code' => 'code-1', 'state' => 'state-1'])->getRedirectUrl();
		$this->ok(str_contains($redirect_url, 'dispSocialloginMemberSignup'), "이메일을 입력받는 화면으로 이동: {$redirect_url}");
		$this->same(0, Fixture::memberCount());
	}

	/** 네이버와 카카오의 실명은 회원의 이름에만 저장하고, 공개되는 닉네임과 SNS 이름에는 사용하지 않는다. */
	public function testRealNameIsNotNickname(): void
	{
		foreach ([
			['naver', 'https://nid.naver.com/oauth2.0/token', 'GET', 'https://openapi.naver.com/v1/nid/me', ['response' => ['id' => 'n-1', 'email' => 'n@test.invalid', 'name' => '홍길동', 'nickname' => '별명']]],
			['kakao', 'https://kauth.kakao.com/oauth/token', 'POST', 'https://kapi.kakao.com/v2/user/me', ['id' => 1, 'kakao_account' => ['email' => 'k@test.invalid', 'is_email_valid' => true, 'is_email_verified' => true, 'name' => '홍길동', 'profile' => ['nickname' => '별명']]]],
		] as [$service, $token_url, $method, $profile_url, $profile])
		{
			foreach ([[], ['homepage']] as $required)
			{
				Fixture::reset();
				Fixture::memberConfig([], $required);
				Fixture::startAuth($service);
				MockHttp::on('POST', $token_url, ['access_token' => 'a', 'refresh_token' => 'r']);
				MockHttp::on($method, $profile_url, $profile);
				Fixture::call('Connect', 'procSocialloginCallback', ['service' => $service, 'code' => 'code-1', 'state' => 'state-1']);
				if ($required)
				{
					$this->_signup(['nick_name' => $_SESSION['tmp_sociallogin_input_add_info']['nick_name'], 'homepage' => 'https://home.test']);
				}
				$member = Fixture::rows("SELECT * FROM member WHERE is_admin <> 'Y'")[0];
				$this->same(['홍길동', '별명', '별명'], [$member->user_name, $member->nick_name, Fixture::rows('SELECT name FROM sociallogin')[0]->name], $service . json_encode($required));
			}
		}
	}

	/** 같은 이메일의 기존 계정에 자동으로 연결하면 SNS 이메일만으로 남의 계정에 들어갈 수 있다. */
	public function testExistingEmailIsNotTakenOver(): void
	{
		$member_srl = Fixture::member(['email_address' => 'sns@test.invalid']);
		$this->rejects(fn() => Fixture::google(), 'msg_can_not_sns_login_by_email');
		$this->same([1, 0, 0], [Fixture::memberCount(), Fixture::count('sociallogin'), Session::getMemberSrl()]);
		$this->ok($member_srl > 0, '기존 회원');
		$this->same([['login', 'google', 'error', 'msg_can_not_sns_login_by_email']], Fixture::logs(), '거부한 이유를 기록한다');
	}

	public function testDuplicateNickname(): void
	{
		Fixture::member(['nick_name' => '홍길동']);
		Fixture::google();
		$this->same([2, 1], [Fixture::memberCount(), Fixture::count('member', "nick_name LIKE '홍길동____'")], '뒤에 숫자를 붙인다');
	}

	public function testSignupDisabledBySite(): void
	{
		Fixture::memberConfig(['enable_join' => 'N']);
		$this->rejects(fn() => Fixture::google());
		$this->same([0, 0], [Fixture::memberCount(), Fixture::count('sociallogin')]);
		$this->ok(!isset($_SESSION['tmp_sociallogin_input_add_info']), '실패하면 가입 정보를 지운다');
	}

	public function testRequiredFieldNeedsForm(): void
	{
		Fixture::memberConfig([], ['homepage']);
		$this->_startsSignup();
		$this->rejects(fn() => $this->_signup(), null, '필수 항목 누락');
		$this->same(0, Fixture::memberCount());

		$this->_signup(['homepage' => 'https://home.test', 'email_address' => 'other@test.invalid', 'user_name' => '사칭']);
		$member = Fixture::rows("SELECT * FROM member WHERE is_admin <> 'Y'")[0];
		$this->same(['sns@test.invalid', '홍길동', '새회원'], [$member->email_address, $member->user_name, $member->nick_name], 'SNS에서 받은 값은 요청으로 바꿀 수 없다');
		$this->same([1, 'google-1'], [Fixture::count('sociallogin'), Fixture::rows('SELECT service_id FROM sociallogin')[0]->service_id]);
	}

	public function testSignupWithoutSnsSession(): void
	{
		$this->rejects(fn() => $this->_signup(['email_address' => 'a@test.invalid']), null, '가입 처리');
		$this->rejects(fn() => Fixture::call('User', 'dispSocialloginMemberSignup'), null, '가입 화면');
		$this->rejects(fn() => Fixture::call('User', 'dispSocialloginMemberAgreement'), null, '약관 화면');
		$this->rejects(fn() => Fixture::call('User', 'procSocialloginSendEmailCode', ['email_address' => 'a@test.invalid']), null, '인증코드 발송');
		$this->same(0, Fixture::memberCount());
	}

	public function testAgreement(): void
	{
		Fixture::memberConfig(['agreements' => Fixture::agreements()]);
		$this->_startsSignup();
		$this->ok(str_contains(strval(Fixture::call('User', 'dispSocialloginMemberSignup')->getRedirectUrl()), 'dispSocialloginMemberAgreement'), '동의하기 전에는 가입 화면을 열 수 없다');
		$this->rejects(fn() => $this->_signup(['accept_agreement' => [1 => 'Y', 2 => 'Y']]), null, '동의 화면을 거치지 않은 가입');

		foreach ([null, 'Y', [2 => 'Y'], [1 => 'N']] as $accept)
		{
			$this->rejects(fn() => Fixture::call('User', 'procSocialloginMemberAgreement', ['accept_agreement' => $accept]), 'msg_agreement_required', json_encode($accept));
		}
		Fixture::call('User', 'procSocialloginMemberAgreement', ['accept_agreement' => [1 => 'Y']]);
		$this->_signup(['accept_agreement' => [1 => 'Y', 2 => 'Y']]);
		$this->same([[1, 'Y'], [2, 'N']], array_map(fn($row) => [(int)$row->agreement_sequence, $row->agreed], Fixture::rows('SELECT * FROM member_agreed ORDER BY agreement_sequence')), '동의 화면에서 선택한 내용만 저장하고 사용하지 않는 약관은 제외한다');
	}

	public function testCancelAgreement(): void
	{
		Fixture::memberConfig(['agreements' => Fixture::agreements()]);
		$this->_startsSignup();
		Fixture::call('User', 'procSocialloginMemberAgreement', ['cancel' => 'Y']);
		$this->ok(empty($_SESSION['sociallogin_access_data']), '가입 정보를 지운다');
		$this->rejects(fn() => $this->_signup(), null, '취소한 가입');
	}

	/** 추가 정보를 입력하는 동안 같은 SNS가 다른 회원에게 연결된 경우 */
	public function testSnsLinkedDuringSignup(): void
	{
		Fixture::memberConfig([], ['homepage']);
		$this->_startsSignup();
		Fixture::link(Fixture::member(), 'google', 'google-1');
		$this->rejects(fn() => $this->_signup(['homepage' => 'https://home.test']), 'msg_already_registed_sns');
		$this->same([1, 1], [Fixture::memberCount(), Fixture::count('sociallogin')]);
	}

	/** 중단한 가입 정보가 남아 다음에 로그인한 SNS와 섞이면 안 된다. */
	public function testAbandonedSignupDoesNotLeak(): void
	{
		Fixture::memberConfig([], ['homepage']);
		$this->_startsSignup();
		$this->_startsSignup(['sub' => 'google-2', 'email' => 'second@test.invalid']);
		$this->_signup(['homepage' => 'https://home.test']);
		$this->same(['google-2', 'second@test.invalid'], [Fixture::rows('SELECT service_id FROM sociallogin')[0]->service_id, Fixture::rows("SELECT email_address FROM member WHERE is_admin <> 'Y'")[0]->email_address]);
	}

	/** 탈퇴 후 다시 가입하면서 가입 포인트를 반복해서 받는 것을 막는다. */
	public function testRejoinGetsNoSignupPoint(): void
	{
		$config = \ModuleModel::getModuleConfig('point');
		$original = serialize($config);
		$config->able_module = 'Y';
		$config->signup_point = 10;
		Fixture::saveConfig('point', $config);
		// 포인트 모듈은 사용하도록 설정한 뒤 업데이트해야 트리거를 등록한다
		getController('install')->updateModule('point');
		(new \ReflectionProperty(\Point::class, '_config'))->setValue(null, null);
		MockHttp::on('POST', 'https://oauth2.googleapis.com/revoke', MockHttp::response(200));
		try
		{
			foreach ([10, 0] as $expected)
			{
				Fixture::login(null);
				Fixture::google();
				$member_srl = Session::getMemberSrl();
				$this->same($expected, (int)Fixture::rows('SELECT point FROM point WHERE member_srl = ?', [$member_srl])[0]->point, $expected ? '첫 가입' : '재가입');
				$this->ok(\MemberController::getInstance()->deleteMember($member_srl)->toBool(), '탈퇴');
				$this->same(0, Fixture::count('sociallogin'), '탈퇴하면 연결을 지운다');
			}
		}
		finally
		{
			Fixture::saveConfig('point', unserialize($original));
		}
	}

	public function testCaptcha(): void
	{
		Fixture::enableCaptcha();
		$this->_startsSignup();
		$this->rejects(fn() => $this->_signup(), null, '캡차 응답 없음');
		MockHttp::on('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', ['success' => false], ['success' => true]);
		$this->rejects(fn() => $this->_signup(['g-recaptcha-response' => 'bad']), null, '잘못된 응답');
		$this->same(0, Fixture::memberCount());
		$this->_signup(['g-recaptcha-response' => 'good']);
		$this->same(1, Fixture::memberCount(), '오류 후 다시 제출할 수 있다');
	}

	public function testProfileImage(): void
	{
		$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
		foreach ([
			'정상 이미지' => [MockHttp::response(200, $png), true],
			'이미지가 아닌 파일' => [MockHttp::response(200, '<?php echo 1;'), false],
			'없는 이미지' => [MockHttp::response(404, 'x'), false],
			'연결 실패' => [null, false],
			'다른 주소로 이동' => [MockHttp::response(302, '', ['Location' => 'http://127.0.0.1/']), false],
			'5MB 초과' => [MockHttp::response(200, $png . str_repeat("\0", 5 * 1024 * 1024)), false],
		] as $label => [$response, $saved])
		{
			Fixture::reset();
			MockHttp::on('GET', 'https://img.test/a.php', $response);
			Fixture::google(['picture' => 'https://img.test/a.php']);
			$this->same([1, 1], [Fixture::memberCount(), Fixture::count('sociallogin')], "{$label}: 이미지에 문제가 있어도 가입한다");
			$image = \MemberModel::getProfileImage(Session::getMemberSrl());
			$this->same($saved, !empty($image->file), "{$label}: 프로필 이미지");
			$this->ok(!$saved || str_ends_with($image->file, '.png'), "{$label}: 확장자는 파일 내용으로 정한다");
			$this->same([], glob(\RX_BASEDIR . 'files/cache/tmp/*profile.tmp'), "{$label}: 임시 파일이 남으면 안 된다");
			\MemberController::getInstance()->procMemberDeleteProfileImage(Session::getMemberSrl());
		}
	}

	/** SNS에서 받은 값은 화면에 입력란이 없으므로, HTML을 고쳐 다른 값을 보내도 무시해야 한다. */
	public function testSocialValuesCannotBeOverwritten(): void
	{
		Fixture::memberConfig([], ['homepage', 'blog', 'birthday']);
		MockHttp::on('GET', 'https://img.test/a.png', MockHttp::response(200, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')));
		$this->_startsSignup(['picture' => 'https://img.test/a.png']);
		foreach (['user_name' => '홍길동', 'homepage' => 'https://sns.test', 'blog' => 'https://blog.test', 'birthday' => '19900102'] as $name => $value)
		{
			$_SESSION['sociallogin_access_data']->{$name} = $value;
		}

		$this->_signup([
			'user_name' => '위조', 'email_address' => 'forged@test.invalid', 'homepage' => 'https://forged.test', 'blog' => 'https://forged.test',
			'birthday' => '20200101', 'birthday_ui' => '2020-01-01', 'profile_image' => ['name' => 'a.png', 'tmp_name' => '/tmp/forged.png'],
		]);
		$member = Fixture::rows("SELECT * FROM member WHERE is_admin <> 'Y'")[0];
		$this->same(['홍길동', 'sns@test.invalid', 'https://sns.test', 'https://blog.test', '19900102'], [$member->user_name, $member->email_address, $member->homepage, $member->blog, strval($member->birthday)]);
		$this->ok(!\Context::get('profile_image'), '끼워 넣은 이미지를 회원 모듈에 전달하지 않는다');
		$this->ok(!empty(\MemberModel::getProfileImage($member->member_srl)->file), 'SNS 프로필 이미지를 저장한다');
		\MemberController::getInstance()->procMemberDeleteProfileImage($member->member_srl);
	}

	/** SNS 가입 정보가 세션에 남은 채 일반 회원가입을 이용해도 다른 주소의 메일 인증을 건너뛸 수 없어야 한다. */
	public function testCoreSignupCannotSkipEmailConfirm(): void
	{
		Fixture::memberConfig(['enable_confirm' => 'Y'], ['homepage']);
		$this->_startsSignup();
		Fixture::newRequest(['email_address' => 'victim@test.invalid', 'user_id' => 'victim', 'user_name' => 'v', 'nick_name' => 'victim', 'password' => Fixture::PASSWORD, 'homepage' => 'https://home.test']);
		\Context::setRequestMethod('POST');
		\MemberController::getInstance()->procMemberInsert();
		$member = Fixture::rows("SELECT * FROM member WHERE is_admin <> 'Y'")[0];
		$this->same(['victim@test.invalid', 'Y', 'UNAUTHED', 0], [$member->email_address, $member->denied, $member->status, Session::getMemberSrl()]);
	}

	public function testVerifiedSnsEmailSkipsConfirm(): void
	{
		Fixture::memberConfig(['enable_confirm' => 'Y']);
		Fixture::google();
		$this->same(1, Fixture::count('member', "email_address = 'sns@test.invalid' AND denied = 'N'"));
	}
}
