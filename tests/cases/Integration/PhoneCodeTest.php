<?php

namespace Rhymix\Modules\Sociallogin\Tests\Cases\Integration;

use Rhymix\Modules\Sociallogin\Models\Config;
use Rhymix\Modules\Sociallogin\Tests\Lib\Fixture;
use Rhymix\Modules\Sociallogin\Tests\Lib\TestCase;

/**
 * SNS로 가입하면서 전화번호를 문자로 인증하는 과정. 발송과 확인은 회원 모듈이 처리한다.
 */
class PhoneCodeTest extends TestCase
{
	protected const PHONE = '010-2345-6789';

	protected function _configure(bool $use = true, string $verify = 'Y', string $email = 'N'): void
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
		Fixture::config(['use_for_phone_auth' => 'Y', 'verify_unverified_email' => $email]);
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
