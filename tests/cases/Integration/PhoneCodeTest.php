<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Modules\Sociallogin\Models\Config;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\MockHttp;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * SNS로 가입하면서 전화번호를 문자로 인증하는 과정. 발송과 확인은 회원 모듈이 처리한다.
 */
class PhoneCodeTest extends TestCase
{
	protected const PHONE = '010-2345-6789';

	protected function _configure(bool $use = true, string $verify = 'Y', string $email = 'N', string $required = 'Y'): void
	{
		Fixture::memberConfig(['enable_confirm' => $email, 'phone_number_verify_by_sms' => $verify, 'phone_number_default_country' => 'KOR']);
		$config = \MemberModel::getMemberConfig();
		foreach ($config->signupForm as $item)
		{
			if ($item->name === 'phone_number')
			{
				$item->isUse = $use;
				$item->required = false;
			}
		}
		Fixture::saveConfig('member', $config);
		Fixture::config(['use_for_phone_auth' => $required, 'verify_unverified_email' => $email]);
	}

	protected function _send(): void
	{
		Fixture::newRequest(['phone_country' => 'KOR', 'phone_number' => self::PHONE]);
		$this->ok(\MemberController::getInstance()->procMemberSendVerificationSMS()->toBool(), '발송');
	}

	protected function _confirm(): void
	{
		Fixture::newRequest(['code' => strval($_SESSION['verify_by_sms']['code'])]);
		$this->ok(\MemberController::getInstance()->procMemberConfirmVerificationSMS()->toBool(), '확인');
	}

	protected function _signup(string $phone = self::PHONE, array $vars = [])
	{
		return Fixture::call('User', 'procSocialloginMemberSignup', $vars + ['nick_name' => '새회원', 'phone_country' => 'KOR', 'phone_number' => $phone]);
	}

	/** 가입 화면을 열고 [이메일 입력란 표시 여부, 전화번호 항목]을 돌려준다. */
	protected function _screen(): array
	{
		Fixture::call('User', 'dispSocialloginMemberSignup', ['mid' => 'member']);
		foreach (\Context::get('formTags') as $formTag)
		{
			if ($formTag->name === 'phone_number')
			{
				return [\Context::get('identifierForm')->show, $formTag];
			}
		}
		return [\Context::get('identifierForm')->show, null];
	}

	public function testPhoneOnly(): void
	{
		$this->_configure();
		$this->ok(str_contains(Fixture::google()->getRedirectUrl(), 'dispSocialloginMemberSignup'), '가입 화면으로 이동');
		[$show_email, $formTag] = $this->_screen();
		$this->same(false, $show_email, '이메일 인증은 표시하지 않는다');
		$this->ok(str_contains($formTag->inputTag, 'data-phone-code-send') && !str_contains($formTag->inputTag, 'class="btn verifySMS'), '회원 모듈의 버튼을 다시 받을 수 있는 버튼으로 바꾼다');
		$this->ok(str_contains($formTag->title, '<em'), '필수 표시');

		$this->rejects(fn() => $this->_signup(), 'msg_use_for_phone_auth', '인증하지 않음');
		$this->rejects(fn() => $this->_signup(''), 'msg_use_for_phone_auth', '빈 번호');
		$this->_send();
		$this->rejects(fn() => $this->_signup(), 'msg_use_for_phone_auth', '코드를 확인하지 않음');
		$_SESSION['verify_by_sms']['count'] = 9;
		$this->_send();
		$this->same(0, $_SESSION['verify_by_sms']['count'], '다시 받으면 새 코드로 확인한다');
		$this->_confirm();
		$this->rejects(fn() => $this->_signup('010-9999-8888'), 'msg_use_for_phone_auth', '인증한 번호와 다른 번호');
		$this->rejects(fn() => $this->_signup(''), 'msg_use_for_phone_auth', '인증 후 빈 번호');
		$this->same(0, Fixture::memberCount());

		$formTag = $this->_screen()[1];
		$this->ok(str_contains($formTag->inputTag, 'value="' . self::PHONE . '" readonly') && !str_contains($formTag->inputTag, 'data-phone-code'), '다시 열어도 인증한 번호를 유지한다');

		$this->_signup();
		$this->same([1, 1], [Fixture::count('member', "phone_number = '01023456789' AND phone_country = 'KOR'"), Fixture::count('sociallogin')]);
	}

	/** 가입 시 전화번호 인증을 켜면 SNS에서 받은 번호도 문자 인증을 그대로 거쳐야 한다. */
	public function testSocialPhoneIsPrefilledButNotTrusted(): void
	{
		$this->_configure();
		foreach ([
			'naver' => ['https://nid.naver.com/oauth2.0/token', 'GET', 'https://openapi.naver.com/v1/nid/me', ['response' => ['id' => 'n-1', 'email' => 'n@test.invalid', 'mobile' => self::PHONE]]],
			'kakao' => ['https://kauth.kakao.com/oauth/token', 'POST', 'https://kapi.kakao.com/v2/user/me', ['id' => 1, 'kakao_account' => ['email' => 'k@test.invalid', 'is_email_valid' => true, 'is_email_verified' => true, 'phone_number' => '+82 10-2345-6789']]],
		] as $service => [$token_url, $method, $profile_url, $profile])
		{
			Fixture::startAuth($service);
			MockHttp::on('POST', $token_url, ['access_token' => 'a', 'refresh_token' => 'r']);
			MockHttp::on($method, $profile_url, $profile);
			Fixture::call('Connect', 'procSocialloginCallback', ['service' => $service, 'code' => 'code-1', 'state' => 'state-1']);
			$tag = $this->_screen()[1]->inputTag;
			$this->ok(str_contains($tag, 'value="' . self::PHONE . '"') && !str_contains($tag, 'readonly') && str_contains($tag, 'data-phone-code-send'), "{$service}: 번호를 채우고 인증 버튼을 유지한다");
			$this->rejects(fn() => $this->_signup(), 'msg_use_for_phone_auth', "{$service}: 인증하지 않음");
		}
		$this->same(0, Fixture::memberCount());

		$this->_send();
		$this->_confirm();
		$this->_signup();
		$this->same(1, Fixture::count('member', "phone_number = '01023456789' AND phone_country = 'KOR'"));
	}

	/** 가입 시 전화번호 인증을 끄면 SNS에서 받은 번호는 인증된 것으로 취급하고, 요청으로 바꿀 수 없어야 한다. */
	public function testSocialPhoneIsTrustedWhenNotRequired(): void
	{
		$this->_configure(true, 'Y', 'N', 'N');
		$config = \MemberModel::getMemberConfig();
		foreach ($config->signupForm as $item)
		{
			if ($item->name === 'phone_number')
			{
				$item->required = true;
			}
		}
		Fixture::saveConfig('member', $config);

		Fixture::google();
		$this->ok(str_contains($this->_screen()[1]->inputTag, 'data-phone-code-send'), '번호를 받지 못하면 인증 버튼을 유지한다');
		$this->same(false, $this->_signup()->toBool(), '번호를 받지 못하면 인증 없이 가입할 수 없다');

		$_SESSION['sociallogin_access_data']->phone_number = '+82 10-2345-6789';
		$tag = $this->_screen()[1]->inputTag;
		$this->ok(str_contains($tag, 'value="' . self::PHONE . '" readonly') && !str_contains($tag, 'data-phone-code') && !str_contains($tag, 'verifySMS'), '인증 버튼을 제거한다');
		$this->ok(!isset($_SESSION['verify_by_sms']), '화면을 여는 것만으로 일반 가입에 쓸 수 있는 인증 결과를 남기지 않는다');

		$this->_signup('010-9999-8888');
		$this->same(1, Fixture::count('member', "phone_number = '01023456789' AND phone_country = 'KOR'"), '요청 값 대신 SNS에서 받은 번호를 저장한다');
		$this->same([0, false], [Fixture::count('member', "phone_number = '01099998888'"), isset($_SESSION['verify_by_sms'])]);
	}

	public function testDuplicateSocialPhoneIsNotFixed(): void
	{
		$this->_configure(true, 'Y', 'N', 'N');
		\Rhymix\Framework\DB::getInstance()->query("UPDATE `member` SET phone_number = '01023456789', phone_country = 'KOR' WHERE is_admin = 'Y'");
		try
		{
			Fixture::google(['email' => '']);
			$_SESSION['sociallogin_access_data']->phone_number = self::PHONE;
			$tag = $this->_screen()[1]->inputTag;
			$this->ok(!str_contains($tag, 'readonly') && str_contains($tag, 'data-phone-code-send'), '다른 회원의 번호이면 다른 번호로 인증할 수 있다');
			$this->ok(str_contains($tag, 'is-warning') && str_contains($tag, '>' . lang('sociallogin.msg_sns_phone_in_use')), '인증이 필요한 이유를 안내한다');

			$_SESSION['sociallogin_access_data']->phone_number = '010-9999-8888';
			$this->ok(!str_contains($this->_screen()[1]->inputTag, 'is-warning'), '사용 중이 아닌 번호에는 안내하지 않는다');
			$_SESSION['sociallogin_access_data']->phone_number = '';
			$this->ok(!str_contains($this->_screen()[1]->inputTag, 'is-warning'), '번호를 받지 못하면 안내하지 않는다');

			// 화면의 스크립트는 회원 모듈의 오류 문구로 중복을 구분하므로 문구가 같아야 한다
			Fixture::newRequest(['phone_country' => 'KOR', 'phone_number' => '01023456789']);
			$output = \MemberController::getInstance()->procMemberSendVerificationSMS();
			$this->same([false, true], [$output->toBool(), str_contains($tag, 'data-in-use-error="' . lang($output->getMessage()) . '"')], '사용 중인 번호로 인증코드를 받으려고 할 때');
		}
		finally
		{
			\Rhymix\Framework\DB::getInstance()->query("UPDATE `member` SET phone_number = '', phone_country = '' WHERE is_admin = 'Y'");
		}
	}

	public function testSocialPhoneFormats(): void
	{
		foreach ([
			['+82 10-2345-6789', 'N', 'KOR', '010-2345-6789'],
			['+82 010-2345-6789', 'Y', null, '010-2345-6789'],
			['+81 90-1234-5678', 'N', 'JPN', '90-1234-5678'],
			['+81 90-1234-5678', 'Y', null, ''],
			['+999 1234', 'N', 'KOR', ''],
			['1234', 'N', 'KOR', ''],
			['+81 1"><script>', 'N', 'KOR', ''],
			['', 'N', 'KOR', ''],
		] as [$phone, $hide_country, $country, $expected])
		{
			Fixture::reset();
			$this->_configure();
			$config = \MemberModel::getMemberConfig();
			$config->phone_number_hide_country = $hide_country;
			Fixture::saveConfig('member', $config);
			Fixture::google();
			$_SESSION['sociallogin_access_data']->phone_number = $phone;
			$tag = $this->_screen()[1]->inputTag;
			preg_match('/<option value="([A-Z]+)" selected/', $tag, $selected);
			$this->ok(str_contains($tag, 'class="phone_number" value="' . $expected . '"'), "{$phone}: 번호");
			$this->same([$country, $country ? 1 : 0], [$selected[1] ?? null, substr_count($tag, 'selected="selected"')], "{$phone}: 국가");
		}

		// 문자 인증을 사용하지 않아도 번호는 채운다
		Fixture::reset();
		$this->_configure(true, 'N');
		Fixture::google(['email' => '']);
		$_SESSION['sociallogin_access_data']->phone_number = self::PHONE;
		$tag = $this->_screen()[1]->inputTag;
		$this->ok(str_contains($tag, 'value="' . self::PHONE . '"') && !str_contains($tag, 'data-phone-code'), '문자 인증 미사용');
	}

	public function testEmailAndPhoneOnSameScreen(): void
	{
		$this->_configure(true, 'Y', 'Y');
		Fixture::google(['email' => 'unverified@test.invalid', 'email_verified' => false]);
		[$show_email, $formTag] = $this->_screen();
		$this->same([true, true], [$show_email, $formTag !== null]);

		$this->_send();
		$this->_confirm();
		$this->rejects(fn() => $this->_signup(self::PHONE, ['email_address' => 'me@test.invalid']), 'msg_email_code_required', '전화번호만 인증');
		Fixture::call('User', 'procSocialloginSendEmailCode', ['email_address' => 'me@test.invalid']);
		Fixture::call('User', 'procSocialloginConfirmEmailCode', ['code' => $_SESSION['sociallogin_email_code']['code']]);
		$this->_signup(self::PHONE, ['email_address' => 'me@test.invalid']);
		$this->same(1, Fixture::count('member', "email_address = 'me@test.invalid' AND phone_number = '01023456789'"));
	}

	/** 회원 모듈에서 인증할 수 없으면 켜 둔 설정도 적용하지 않고, 새로 켤 수도 없다. */
	public function testNeedsMemberSetting(): void
	{
		foreach ([[true, 'Y', true], [true, 'N', false], [false, 'Y', false]] as [$use, $verify, $expected])
		{
			$label = json_encode([$use, $verify]);
			Fixture::reset();
			$this->_configure($use, $verify);
			$this->same($expected, Config::isPhoneVerificationRequired(), $label);
			$this->same($expected, str_contains(Fixture::google()->getRedirectUrl(), 'dispSocialloginMemberSignup'), "{$label}: 가입 화면");

			Fixture::loginAdmin();
			Fixture::call('Admin', 'procSocialloginAdminSetting', ['use_for_phone_auth' => 'Y']);
			$this->same($expected ? 'Y' : 'N', Fixture::savedConfig()->use_for_phone_auth, "{$label}: 저장");
		}
	}
}
