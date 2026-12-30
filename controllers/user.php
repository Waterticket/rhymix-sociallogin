<?php

namespace Rhymix\Modules\Sociallogin\Controllers;

use Context;
use MemberController;
use MemberModel;
use Mobile;
use Rhymix\Framework\Exceptions\InvalidRequest;
use Rhymix\Framework\Exception;
use Rhymix\Framework\i18n;
use Rhymix\Framework\Korea;
use Rhymix\Framework\Pagination;
use Rhymix\Framework\Session;
use Rhymix\Modules\Sociallogin\Base;
use Rhymix\Modules\Sociallogin\Models\Agreement as AgreementModel;
use Rhymix\Modules\Sociallogin\Models\Config as ConfigModel;
use Rhymix\Modules\Sociallogin\Models\User as UserModel;

class User extends Base
{
	/**
	 * 이메일 인증코드의 유효 시간 (초)와 최대 입력 횟수
	 */
	public const EMAIL_CODE_LIFETIME = 600;
	public const EMAIL_CODE_MAX_ATTEMPTS = 5;

	/**
	 * @brief Initialization
	 */
	public function init()
	{
		$config = $this->getConfig();
		if (Mobile::isFromMobilePhone() && !empty($config->mskin))
		{
			$this->setTemplatePath(sprintf('%sm.skins/%s/', $this->module_path, $config->mskin));
		}
		else
		{
			$this->setTemplatePath(sprintf('%sskins/%s/', $this->module_path, $config->skin ?? 'default'));
		}

		Context::set('config', $config);
		Context::set('privacy_policy_url', $config->privacy_policy_url);
		Context::loadFile([$this->module_path . 'views/js/sociallogin.js', 'body']);
	}

	/**
	 * @brief SNS 로그인 관리
	 */
	public function dispSocialloginSnsManage()
	{
		if (self::getConfig()->sns_manage !== 'Y')
		{
			throw new InvalidRequest;
		}

		if (!Context::get('is_logged'))
		{
			throw new Exception('msg_not_logged');
		}

		foreach (self::getConfig()->sns_services as $key => $val)
		{
			$args = new \stdClass;
			$sns_info = UserModel::getMemberSnsByService($val);
			
			if (!empty($sns_info->name))
			{
				$args->register = true;
				$args->sns_status = escape($sns_info->name);
				if (preg_match('!^https?://!i', $sns_info->profile_url ?? ''))
				{
					$args->sns_status = sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', escape($sns_info->profile_url), $args->sns_status);
				}
			}
			else
			{
				$args->register = false;
				$args->auth_url = ConfigModel::getAuthUrl($val, 'register');
				$args->sns_status = Context::getLang('status_sns_no_register');
			}

			$args->service = $val;

			$sns_services[$key] = $args;
		}
		Context::set('sns_services', $sns_services);

		\MemberView::setMemberPageBrowserTitle(lang('sociallogin.sns_manage'));
		$this->setTemplateFile('sns_manage');
	}

	/**
	 * @brief SNS 연결 진행
	 */
	public function dispSocialloginConnectSns()
	{
		if (isCrawler())
		{
			throw new InvalidRequest;
		}
		
		$service = Context::get('service');
		if (!$service || !in_array($service, self::getConfig()->sns_services))
		{
			throw new Exception('msg_not_support_service_login');
		}
		if (!$oDriver = $this->getDriver($service))
		{
			throw new InvalidRequest;
		}
		
		if (!$type = Context::get('type'))
		{
			throw new InvalidRequest;
		}

		if ($type == 'register' && !Context::get('is_logged'))
		{
			throw new Exception('msg_not_logged');
		}
		else if ($type == 'login' && Context::get('is_logged'))
		{
			throw new Exception('already_logged');
		}

		// 새로운 SNS를 연결하려면 먼저 비밀번호 또는 이미 연결된 SNS로 본인 확인
		if ($type == 'register' && !UserModel::isRegisterVerified())
		{
			$_SESSION['sociallogin_target'] = 'dispSocialloginSnsManage';
			$this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberAuthRecheck'));
			return;
		}

		// API 키가 없으면 SNS로 이동하지 않고 중단. 관리자가 설정 누락을 알 수 있도록 버튼은 숨기지 않음
		if (!$oDriver->isConfigured())
		{
			throw new Exception(sprintf(lang('sociallogin.msg_api_key_not_configured'), escape(self::getServiceName($service))));
		}

		$_SESSION['sociallogin_auth']['service'] = $service;
		$_SESSION['sociallogin_auth']['type'] = $type;
		$_SESSION['sociallogin_auth']['mid'] = Context::get('mid');
		$_SESSION['sociallogin_auth']['redirect'] = Context::get('redirect');
		$_SESSION['sociallogin_auth']['state'] = \Rhymix\Framework\Security::getRandom(32);

		$this->setRedirectUrl($oDriver->createAuthUrl($type));

		// 로그 기록
		$info = new \stdClass;
		$info->sns = $service;
		$info->type = $type;
		self::logRecord($this->act, $info);
	}

	/**
	 * @brief SNS 프로필
	 */
	public function dispSocialloginSnsProfile()
	{
		if (self::getConfig()->sns_profile != 'Y')
		{
			throw new InvalidRequest;
		}

		if (!Context::get('member_srl'))
		{
			throw new InvalidRequest;
		}

		if (!($member_info = MemberModel::getMemberInfoByMemberSrl(Context::get('member_srl'))) || empty($member_info->member_srl))
		{
			throw new InvalidRequest;
		}

		Context::set('member_info', $member_info);

		foreach (self::getConfig()->sns_services as $key => $val)
		{
			if (!($sns_info = UserModel::getMemberSnsByService($val, $member_info->member_srl)) || !$sns_info->name)
			{
				continue;
			}

			$args = new \stdClass;
			$args->profile_name = $sns_info->name;
			$args->profile_url = $sns_info->profile_url;
			$args->service = $val;

			$sns_services[$key] = $args;
		}

		Context::set('sns_services', $sns_services);

		\MemberView::setMemberPageBrowserTitle(lang('sociallogin.sns_profile'));
		$this->setTemplateFile('sns_profile');
	}
	
	/**
	 * SNS 연결 해제
	 */
	public function procSocialloginSnsClear()
	{
		if (!$this->user->isMember())
		{
			throw new Exception('msg_not_logged');
		}

		if (!$service = Context::get('service'))
		{
			throw new InvalidRequest;
		}

		if (!$oDriver = $this->getDriver($service))
		{
			throw new InvalidRequest;
		}

		if (!($sns_info = UserModel::getMemberSnsByService($service)) || !$sns_info->name)
		{
			throw new InvalidRequest;
		}

		if (self::getConfig()->sns_login == 'Y' && self::getConfig()->default_signup != 'Y')
		{
			// TODO(BJRambo) : check get to list;
			$sns_list = UserModel::getMemberSnsList();

			if (!is_array($sns_list))
			{
				$sns_list = array($sns_list);
			}

			if (count($sns_list) < 2)
			{
				throw new Exception('msg_not_clear_sns_one');
			}
		}

		$args = new \stdClass;
		$args->service = $service;
		$args->member_srl = Session::getMemberSrl();

		$output = executeQuery('sociallogin.deleteMemberSns', $args);
		if (!$output->toBool())
		{
			return $output;
		}

		// 토큰 파기
		$oDriver->disconnectMember($sns_info);

		// 로그 기록
		$info = new \stdClass;
		$info->sns = $service;
		self::logRecord($this->act, $info);

		$this->setMessage('msg_success_sns_register_clear');

		$this->setRedirectUrl(getNotEncodedUrl('', 'mid', Context::get('mid'), 'act', 'dispSocialloginSnsManage'));
	}

	/**
	 * SNS 가입 또는 로그인 중 약관 동의 화면
	 */
	public function dispSocialloginMemberAgreement()
	{
		$agreements = AgreementModel::getSessionAgreements();

		$oMemberView = \MemberView::getInstance();
		if (!$oMemberView->checkMidAndRedirect())
		{
			$this->setRedirectUrl($oMemberView->getRedirectUrl());
			return;
		}

		Context::set('agreements', $agreements);
		Context::set('is_signup', empty($_SESSION['sociallogin_pending_login']));
		\MemberView::setMemberPageBrowserTitle(lang('sociallogin.agreement_title'));
		$this->setTemplateFile('agreement');
	}

	/**
	 * 약관 동의 처리. 가입 중이면 가입 화면으로, 로그인 중이면 로그인을 마치고 추가 정보 입력 화면으로 이동
	 */
	public function procSocialloginMemberAgreement()
	{
		if (Context::get('cancel') === 'Y')
		{
			self::clearSession();
			$this->setRedirectUrl(getNotEncodedUrl(''));
			return;
		}

		$accept_agreement = Context::get('accept_agreement');
		$agreed = [];
		foreach (AgreementModel::getSessionAgreements() as $i => $agreement)
		{
			$agreed[$i] = is_array($accept_agreement) && ($accept_agreement[$i] ?? '') === 'Y' ? 'Y' : 'N';
			if ($agreement->type === 'required' && $agreed[$i] !== 'Y')
			{
				throw new Exception('msg_agreement_required');
			}
		}

		// 가입 중이면 동의 내용을 보관했다가 가입할 때 회원 모듈에 전달
		if (empty($_SESSION['sociallogin_pending_login']))
		{
			$_SESSION['sociallogin_agreed'] = $agreed;
			$this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberSignup'));
			return;
		}

		$pending_login = $_SESSION['sociallogin_pending_login'];
		$member_info = MemberModel::getMemberInfoByMemberSrl($pending_login['member_srl']);
		if (empty($member_info->member_srl))
		{
			self::clearSession();
			throw new InvalidRequest;
		}

		$oDB = \DB::getInstance();
		$oDB->begin();
		foreach ($agreed as $i => $value)
		{
			$args = ['member_srl' => $member_info->member_srl, 'agreement_sequence' => $i, 'agreed' => $value];
			foreach (['member.deleteAgreed', 'member.insertAgreed'] as $query_id)
			{
				$output = executeQuery($query_id, $args);
				if (!$output->toBool())
				{
					$oDB->rollback();
					return $output;
				}
			}
		}
		$oDB->commit();

		unset($_SESSION['sociallogin_pending_login']);
		$output = Connect::getInstance()->completeLogin($member_info, $pending_login['sns_args']);
		if (!$output->toBool())
		{
			return $output;
		}

		$_SESSION['sociallogin_add_info'] = ['member_srl' => $member_info->member_srl, 'redirect_url' => self::getAfterLoginUrl()];
		$this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberAddInfo'));
	}

	/**
	 * 약관 동의 후 로그인한 회원의 미입력 정보 입력 화면
	 */
	public function dispSocialloginMemberAddInfo()
	{
		$redirect_url = $this->_getAddInfoRedirectUrl();

		// 회원정보 수정 화면의 입력 항목을 그대로 사용. 재인증 상태는 이 화면 밖에서 쓸 수 없도록 바로 제거
		$oMemberView = \MemberView::getInstance();
		$_SESSION['rechecked_password_step'] = 'VALIDATE_PASSWORD';
		try
		{
			$oMemberView->dispMemberModifyInfo();
		}
		finally
		{
			unset($_SESSION['rechecked_password_step']);
		}
		if ($oMemberView->getRedirectUrl())
		{
			$this->setRedirectUrl($oMemberView->getRedirectUrl());
			return;
		}

		$formTags = $this->_removeFilledFormTags(Context::get('formTags'), UserModel::getFilledFields($this->user->member_srl));
		if (!$formTags)
		{
			unset($_SESSION['sociallogin_add_info']);
			$this->setRedirectUrl($redirect_url);
			return;
		}

		Context::set('formTags', $formTags);
		Context::set('skip_url', $redirect_url);
		\MemberView::setMemberPageBrowserTitle(lang('sociallogin.add_info_title'));
		$this->setTemplateFile('add_info');
	}

	/**
	 * 미입력 정보 저장. 이미 입력된 항목은 요청 값을 무시하고 기존 값을 유지
	 */
	public function procSocialloginMemberAddInfo()
	{
		$redirect_url = $this->_getAddInfoRedirectUrl();

		$filled = UserModel::getFilledFields($this->user->member_srl);
		foreach ($filled as $name => $value)
		{
			Context::set($name, $value);
		}
		foreach (['allow_mailing', 'allow_message'] as $name)
		{
			Context::set($name, $this->user->{$name});
		}
		if (isset($filled['phone_number']))
		{
			Context::set('phone_country', $this->user->phone_country);
		}

		$_SESSION['rechecked_password_step'] = 'INPUT_DATA';
		try
		{
			$output = MemberController::getInstance()->procMemberModifyInfo();
		}
		finally
		{
			unset($_SESSION['rechecked_password_step']);
		}
		if ($output instanceof \BaseObject && !$output->toBool())
		{
			return $output;
		}

		unset($_SESSION['sociallogin_add_info']);
		$this->setMessage('success_updated');
		$this->setRedirectUrl($redirect_url);
	}

	/**
	 * 약관 동의 직후의 본인인지 확인하고, 추가 정보 입력을 마친 후 이동할 주소를 반환
	 */
	protected function _getAddInfoRedirectUrl(): string
	{
		$add_info = $_SESSION['sociallogin_add_info'] ?? null;
		if (!$this->user->isMember() || !$add_info || $add_info['member_srl'] !== $this->user->member_srl)
		{
			throw new InvalidRequest;
		}

		return $add_info['redirect_url'];
	}

	/**
	 * 이미 입력된 항목을 입력 폼에서 제외
	 */
	protected function _removeFilledFormTags(array $formTags, array $filled): array
	{
		foreach ($formTags as $key => $formTag)
		{
			if (array_key_exists($formTag->name, $filled))
			{
				unset($formTags[$key]);
			}
			elseif ($formTag->name === 'birthday')
			{
				// 회원 모듈의 생일 입력란은 회원 스킨의 스크립트가 있어야 입력할 수 있으므로 브라우저 기본 날짜 입력란으로 대체
				$formTag->inputTag = sprintf('<input type="date" name="birthday_ui" id="birthday" value="" min="%s" max="%s" />', date('Y-m-d', strtotime('-200 years')), date('Y-m-d'));
			}
		}

		return $formTags;
	}

	/**
	 * SNS에서 받아 온 가입 정보 (항목 이름 => 값). 여기에 있는 항목은 직접 입력받지 않음
	 */
	protected function _getSocialSignupValues(): array
	{
		if (empty($_SESSION['sociallogin_access_data']) || empty($_SESSION['tmp_sociallogin_input_add_info']))
		{
			throw new InvalidRequest;
		}

		// 인증되지 않은 주소를 검증하도록 설정했으면 SNS가 인증을 보증하지 않는 이메일은 가입 화면에서 인증코드로 확인
		$access_data = $_SESSION['sociallogin_access_data'];
		return array_filter([
			'user_name' => ($access_data->user_name ?? '') ?: $access_data->name,
			'email_address' => !empty($_SESSION['tmp_sociallogin_input_add_info']['email_trusted']) ? $access_data->email : '',
			'homepage' => $access_data->homepage,
			'blog' => $access_data->blog,
			'birthday' => $access_data->birthday,
			'gender' => $access_data->gender,
			'age' => $access_data->age,
		]);
	}

	public function dispSocialloginMemberSignup()
	{
		$filled = $this->_getSocialSignupValues();

		// 아직 응답하지 않은 약관이 있으면 약관 동의 화면으로 이동
		if (array_diff_key(AgreementModel::getActiveAgreements(), $_SESSION['sociallogin_agreed'] ?? []))
		{
			$this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginMemberAgreement'));
			return;
		}

		$oMemberView = \MemberView::getInstance();
		$oMemberView->dispMemberSignUpForm();
		if ($oMemberView->getRedirectUrl())
		{
			$this->setRedirectUrl($oMemberView->getRedirectUrl());
			return;
		}

		$formTags = Context::get('formTags');

		$sociallogin_access_data = $_SESSION['sociallogin_access_data'];

		$formVars = array(
			'profile_url' => false,
			'profile_image' => false,
			'email' => false,
			'name' => false,
			'nick_name' => false,
		);

		foreach ($formVars as $key => $formVar)
		{
			if(isset($sociallogin_access_data->{$key}))
			{
				$formVars[$key] = true;
			}
		}

		// 회원 아이디는 자동으로 생성하고, 이메일 주소는 아래의 별도 항목으로 입력받음
		$hidden = $filled + ['user_id' => '', 'email_address' => ''];
		if (isset($_SESSION['tmp_sociallogin_input_add_info']['profile_dir']))
		{
			$hidden['profile_image'] = '';
		}
		$formTags = $this->_removeFilledFormTags($formTags, $hidden);

		// SNS 닉네임을 기본값으로 제시
		foreach ($formTags as $formTag)
		{
			if ($formTag->name === 'nick_name')
			{
				$input = new \Rhymix\Modules\Extravar\Models\Value(0, 1, '', 'text');
				$input->parent_type = 'member';
				$input->input_name = $input->input_id = 'nick_name';
				$input->value = $_SESSION['tmp_sociallogin_input_add_info']['nick_name'];
				$formTag->inputTag = $input->getFormHTML();
			}
			elseif ($formTag->name === 'phone_number')
			{
				$this->_setPhoneFormTag($formTag);
			}
		}

		$identifierForm = new \stdClass;
		$identifierForm->title = lang('email_address');
		$identifierForm->name = 'email_address';
		$identifierForm->show = !isset($filled['email_address']);

		Context::set('formVars', $formVars);
		Context::set('formTags', $formTags);
		Context::set('email_confirmation_required', $oMemberView->member_config->enable_confirm);
		Context::set('identifierForm', $identifierForm);

		// 이메일 주소를 직접 입력하고 이메일 인증이 필요한 경우 인증코드 입력란을 표시
		Context::set('verified_email', $this->_getVerifiedEmail());
		Context::set('sns_email', strval($sociallogin_access_data->email));
		if ($identifierForm->show && $oMemberView->member_config->enable_confirm === 'Y')
		{
			Context::loadFile([$this->module_path . 'views/js/verification_code.js', 'body']);
		}

		// 회원 모듈의 가입 캡차는 이 액션에 적용되지 않으므로 직접 표시
		if (\SpamfilterModel::isCaptchaEnabled('signup'))
		{
			Context::set('captcha', \SpamfilterModel::getCaptcha('signup'));
		}

		// Set a template file
		$this->setTemplateFile('signup_form');
	}

	/**
	 * SNS에서 받은 전화번호의 국가와 회원 정보에 입력할 번호. 받지 못했거나 저장할 수 없는 번호이면 null
	 */
	protected function _getSocialPhone(): ?array
	{
		// 국가번호가 없으면 국내 번호로 판단
		$number = trim($_SESSION['sociallogin_access_data']->phone_number ?? '');
		$country = 'KOR';
		if (preg_match('/^\+([0-9]+)[ -]+(.+)$/', $number, $matches))
		{
			$country = i18n::getCountryCodeByCallingCode($matches[1]);
			$number = ($country === 'KOR' ? '0' . ltrim($matches[2], '0') : $matches[2]);
		}
		if ($country === 'KOR')
		{
			$number = Korea::isValidPhoneNumber($number) ? Korea::formatPhoneNumber($number) : '';
		}

		// 국가 선택란을 숨기면 기본 국가로 저장되므로 다른 국가의 번호는 사용하지 않음
		$member_config = MemberModel::getMemberConfig();
		if (!$country || !preg_match('/^[0-9][0-9 -]+$/', $number) || ($member_config->phone_number_hide_country === 'Y' && $member_config->phone_number_default_country !== $country))
		{
			return null;
		}

		return ['country' => $country, 'number' => $number];
	}

	/**
	 * 문자 인증 없이 인증된 것으로 취급할 SNS 전화번호. 가입 시 전화번호 인증을 켜면 SNS에서 받은 번호도 문자로 인증해야 함
	 */
	protected function _getTrustedSocialPhone(): ?array
	{
		if (!ConfigModel::isPhoneVerificationAvailable() || ConfigModel::isPhoneVerificationRequired() || !($phone = $this->_getSocialPhone()))
		{
			return null;
		}

		// 다른 회원이 사용하는 번호로 고정하면 가입할 수 없으므로, 다른 번호를 입력할 수 있도록 제외
		return $this->_isPhoneInUse($phone) ? null : $phone;
	}

	/**
	 * 다른 회원이 이미 사용하고 있어 가입할 수 없는 전화번호인지 검사
	 */
	protected function _isPhoneInUse(array $phone): bool
	{
		return MemberModel::getMemberConfig()->phone_number_allow_duplicate !== 'Y' && MemberModel::getMemberSrlByPhoneNumber(preg_replace('/[^0-9]/', '', $phone['number']), $phone['country']);
	}

	/**
	 * SNS에서 받은 전화번호를 기본값으로 제시하고, 문자 인증을 사용하면 인증 양식을 추가.
	 * 가입 시 전화번호 인증이 꺼져 있으면 SNS에서 받은 번호를 인증된 번호로 표시.
	 *
	 * 전화번호 입력란에 인증코드 받기 버튼을 처음부터 표시하고, 이미 인증했으면 인증한 번호를 표시.
	 * 발송과 확인은 회원 모듈의 액션을 그대로 사용
	 */
	protected function _setPhoneFormTag(object $formTag): void
	{
		$member_config = MemberModel::getMemberConfig();

		if ($phone = $this->_getSocialPhone())
		{
			$formTag->inputTag = str_replace(
				[' selected="selected"', '<option value="' . $phone['country'] . '"', 'class="phone_number" value=""'],
				['', '<option value="' . $phone['country'] . '" selected="selected"', 'class="phone_number" value="' . $phone['number'] . '"'],
				$formTag->inputTag);
		}

		if ($member_config->phone_number_verify_by_sms !== 'Y')
		{
			return;
		}

		if (ConfigModel::isPhoneVerificationRequired() && !str_contains($formTag->title, '<em'))
		{
			$formTag->title = '<em style="color:red">*</em> ' . $formTag->title;
		}

		$auth = $this->_getTrustedSocialPhone() ?? (!empty($_SESSION['verify_by_sms']['status']) ? $_SESSION['verify_by_sms'] : null);
		if ($auth)
		{
			$formTag->inputTag = sprintf('<input type="hidden" name="phone_country" value="%s" /><input type="tel" name="phone_number" id="phone_number" value="%s" readonly="readonly" /><p class="help-block" role="status">%s</p>',
				escape($auth['country']), escape($auth['number']), lang('sociallogin.msg_phone_verified'));
			return;
		}

		$is_in_use = $phone && $this->_isPhoneInUse($phone);

		// 회원 모듈의 인증 버튼은 한 번 누르면 다시 사용할 수 없으므로 이메일 인증과 같은 구성으로 교체
		$formTag->inputTag = preg_replace('~\s*<button type="button" class="btn verifySMS".*$~s', '', $formTag->inputTag) . sprintf(
			'<div class="help-block" data-phone-code><button type="button" class="btn" data-phone-code-send data-resend="%1$s">%2$s</button>' .
			'<div class="verifySMS_input_area" data-phone-code-form hidden><input type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-label="%3$s" placeholder="%3$s" /> ' .
			'<button type="button" class="btn" data-phone-code-confirm>%4$s</button></div></div><p class="help-block%7$s" data-phone-code-message data-in-use-error="%5$s" data-in-use-message="%6$s" role="status">%8$s</p>',
			lang('sociallogin.cmd_resend_email_code'), lang('sociallogin.cmd_send_email_code'), lang('sociallogin.email_code'), lang('sociallogin.cmd_confirm_email_code'),
			escape(lang('member.msg_exists_phone_number')), escape(lang('sociallogin.msg_sns_phone_in_use')),
			$is_in_use ? ' is-warning' : '', $is_in_use ? lang('sociallogin.msg_sns_phone_in_use') : '');
		Context::loadFile($this->module_path . 'views/css/verification_code.css');
		Context::loadFile([$this->module_path . 'views/js/verification_code.js', 'body']);
	}

	/**
	 * 가입 화면에서 직접 입력한 이메일 주소로 인증코드 발송
	 */
	public function procSocialloginSendEmailCode()
	{
		$this->_checkEmailCodeAllowed();

		$email = trim(strval(Context::get('email_address')));
		if (!\Mail::isVaildMailAddress($email) || MemberModel::isDeniedEmailHost($email))
		{
			throw new Exception('msg_email_code_invalid_email');
		}
		if (MemberModel::getMemberSrlByEmailAddress($email))
		{
			throw new Exception(lang('member.msg_exists_email_address'));
		}

		// 회원 모듈의 인증 메일 재발송과 같은 기준으로 발송 간격 제한
		$output = executeQuery('member.getLastAuthLog', [
			'action_types' => ['email_auth_request', 'email_auth_request_failed', 'email_auth_resend', 'email_auth_resend_failed'],
			'ipaddress' => \RX_CLIENT_IP,
		]);
		if ($output->toBool() && $output->data && ztime($output->data->regdate) > time() - 60)
		{
			throw new Exception('msg_email_code_rate_limited');
		}
		MemberController::insertAuthLog(0, 'email_auth_request');

		$code = strval(\Rhymix\Framework\Security::getRandomNumber(100000, 999999));
		$_SESSION['sociallogin_email_code'] = ['email' => $email, 'code' => $code, 'time' => time(), 'count' => 0, 'verified' => false];

		$oMail = new \Rhymix\Framework\Mail();
		$oMail->setSubject(lang('sociallogin.email_code_mail_title'));
		$oMail->setBody(sprintf(lang('sociallogin.email_code_mail_content'), $code, self::EMAIL_CODE_LIFETIME / 60));
		$oMail->addTo($email);
		// 화면에서 기다리는 동안 받을 수 있도록 대기열을 거치지 않고 바로 발송
		if (!$oMail->send(true))
		{
			unset($_SESSION['sociallogin_email_code']);
			throw new Exception('msg_email_code_send_failed');
		}

		$this->setMessage('msg_email_code_sent');
	}

	/**
	 * 이메일 인증코드 확인
	 */
	public function procSocialloginConfirmEmailCode()
	{
		$this->_checkEmailCodeAllowed();

		$auth = $_SESSION['sociallogin_email_code'] ?? null;
		if (!$auth || $auth['time'] < time() - self::EMAIL_CODE_LIFETIME || $auth['count'] >= self::EMAIL_CODE_MAX_ATTEMPTS)
		{
			throw new Exception('msg_email_code_expired');
		}

		$_SESSION['sociallogin_email_code']['count']++;
		if (!hash_equals($auth['code'], trim(strval(Context::get('code')))))
		{
			throw new Exception('msg_email_code_incorrect');
		}

		$_SESSION['sociallogin_email_code']['verified'] = true;
		$this->add('email_address', $auth['email']);
		$this->setMessage('msg_email_code_verified');
	}

	/**
	 * SNS에서 인증된 이메일 주소를 받지 못한 가입이고, 회원 모듈에서 이메일 인증을 사용하는지 확인
	 */
	protected function _checkEmailCodeAllowed(): void
	{
		if (isset($this->_getSocialSignupValues()['email_address']) || MemberModel::getMemberConfig()->enable_confirm !== 'Y')
		{
			throw new InvalidRequest;
		}
	}

	/**
	 * 인증코드로 확인을 마친 이메일 주소
	 */
	protected function _getVerifiedEmail(): string
	{
		$auth = $_SESSION['sociallogin_email_code'] ?? null;
		return !empty($auth['verified']) ? $auth['email'] : '';
	}

	public function procSocialloginMemberSignup()
	{
		$social_values = $this->_getSocialSignupValues();
		$email = $social_values['email_address'] ?? trim(strval(Context::get('email_address')));

		// 직접 입력한 이메일 주소는 인증코드로 확인한 주소와 같아야 함
		if (!isset($social_values['email_address']) && MemberModel::getMemberConfig()->enable_confirm === 'Y' && ($email === '' || $email !== $this->_getVerifiedEmail()))
		{
			throw new Exception('msg_email_code_required');
		}

		// 전화번호가 선택 항목이면 회원 모듈은 잘못된 번호를 비우고 가입시키므로, 문자로 인증한 번호인지 직접 확인
		if (ConfigModel::isPhoneVerificationRequired())
		{
			$phone_auth = $_SESSION['verify_by_sms'] ?? null;
			if (empty($phone_auth['status']) || strval(Context::get('phone_number')) !== strval($phone_auth['number']))
			{
				throw new Exception('msg_use_for_phone_auth');
			}
			Context::set('phone_country', $phone_auth['country'], true);
		}

		// 화면에 고정해서 표시한 SNS 전화번호는 요청 값을 무시하고 SNS에서 받은 값을 사용
		if ($social_phone = $this->_getTrustedSocialPhone())
		{
			Context::set('phone_country', $social_phone['country'], true);
			Context::set('phone_number', $social_phone['number'], true);
		}

		// SNS 프로필 이미지를 사용하면 입력란을 표시하지 않으므로, 요청에 끼워 넣은 파일로 바뀌지 않도록 제거
		if (isset($_SESSION['tmp_sociallogin_input_add_info']['profile_dir']))
		{
			Context::set('profile_image', null, true);
		}

		if (\SpamfilterModel::isCaptchaEnabled('signup'))
		{
			\SpamfilterModel::checkCaptchaResponse();
		}

		Context::setRequestMethod('POST');
		Context::set('password', \Rhymix\Framework\Password::getRandomPassword(13), true);
		foreach ($social_values as $name => $value)
		{
			Context::set($name, $value, true);
		}

		// 약관 동의 화면에서 선택한 내용만 사용
		Context::set('accept_agreement', $_SESSION['sociallogin_agreed'] ?? [], true);

		// 회원 모듈에 가입 요청
		// try 를 쓰는이유는 회원가입시 어떤 실패가 일어나는 경우 BaseObject으로 리턴하지 않기에 에러를 출력하기 위함입니다.
		try
		{
			// 회원 모듈은 세션의 문자 인증 결과를 확인하므로 가입을 요청하는 동안에만 인증된 것으로 표시
			if ($social_phone)
			{
				$_SESSION['verify_by_sms'] = $social_phone + ['status' => true];
			}
			$output = getController('member')->procMemberInsert();
		}
		catch (Exception $exception)
		{
			throw new Exception($exception->getMessage());
		}
		finally
		{
			if ($social_phone)
			{
				unset($_SESSION['verify_by_sms']);
			}
		}


		// 가입 도중 오류가 있다면 즉시 출력
		if (is_object($output) && method_exists($output, 'toBool') && !$output->toBool())
		{
			if ($output->error != -1)
			{
				// 리턴값을 따로 저장.
				$return_output = $output;
			}
			else
			{
				return $output;
			}
		}

		// 가입 완료 체크
		if (!$member_srl = getModel('member')->getMemberSrlByEmailAddress($email))
		{
			throw new Exception('msg_error_register_sns');
		}

		$redirect_url = self::getAfterLoginUrl();
		$service = $_SESSION['sociallogin_access_data']->service ?? '';
		self::clearSession();

		// 가입 완료 후 메세지 출력 (메일 인증 메세지)
		if (isset($return_output))
		{
			return $return_output;
		}
		if ($service !== '')
		{
			ConfigModel::setLastLoginService($service);
		}
		$this->setMessage('가입이 완료되었습니다.');

		$this->setRedirectUrl($redirect_url);
	}

	public function dispSocialloginMemberAuthRecheck()
	{
		$is_logged = Context::get('is_logged');
		if(!$is_logged)
		{
			throw new Exception('msg_not_logged');
		}

		if(empty($_SESSION['sociallogin_target']))
		{
			throw new Exception('msg_invalid_request');
		}

		if($_SESSION['sociallogin_target'] === 'dispMemberLeave')
		{
			$userSNSList = UserModel::getSignupSnsList(Session::getMemberSrl());
		}
		else
		{
			$userSNSList = \Rhymix\Modules\Sociallogin\Models\User::getMemberSnsList(\Rhymix\Framework\Session::getMemberSrl(), 'recheck');
		}
		Context::set('member_sns_list', $userSNSList);

		// SNS 추가 연결은 SNS로 가입한 회원이 아니면 비밀번호로도 본인 확인 가능
		Context::set('use_password_auth', $_SESSION['sociallogin_target'] === 'dispSocialloginSnsManage' && !UserModel::getSignupSnsList(Session::getMemberSrl()));

		\MemberView::setMemberPageBrowserTitle(lang(Context::get('use_password_auth') ? 'sociallogin.recheck_password_title' : 'sociallogin.recheck_sns_title'));
		$this->setTemplateFile('recheck_auth');
	}

	/**
	 * 새로운 SNS를 연결하기 위한 비밀번호 확인. SNS로 가입한 회원은 이미 연결된 SNS로만 인증 가능
	 */
	public function procSocialloginMemberAuthPassword()
	{
		if (!$this->user->isMember())
		{
			throw new \Rhymix\Framework\Exceptions\MustLogin;
		}

		$member_srl = $this->user->member_srl;
		if (UserModel::getSignupSnsList($member_srl))
		{
			throw new \Rhymix\Framework\Exceptions\NotPermitted;
		}

		if (!MemberModel::isValidPassword(MemberModel::getMemberInfoByMemberSrl($member_srl)->password, trim(strval(Context::get('password'))), $member_srl))
		{
			throw new Exception(lang('member.invalid_password'));
		}

		$_SESSION['sociallogin_register_auth'] = ['member_srl' => $member_srl, 'time' => time()];
		unset($_SESSION['sociallogin_target']);

		$this->setMessage('msg_register_auth_success');
		$this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispSocialloginSnsManage'));
	}

	public function dispSocialloginMemberModifyPassword()
	{
		// A message appears if the user is not logged-in
		if(!$this->user->member_srl)
		{
			throw new \Rhymix\Framework\Exceptions\MustLogin;
		}

		/** @var \MemberView $oMemberView */
		$oMemberView = getView('member');
		if (!$oMemberView->checkMidAndRedirect())
		{
			return;
		}

		$memberConfig = $oMemberView->member_config;
		Context::set('member_config', $memberConfig);
		$logged_info = Context::get('logged_info');
		$member_srl = $logged_info->member_srl;

		$columnList = array('member_srl', 'user_id');
		$member_info = MemberModel::getMemberInfoByMemberSrl($member_srl, 0, $columnList);
		Context::set('member_info',$member_info);

		if($memberConfig->identifier == 'user_id')
		{
			Context::set('identifier', 'user_id');
			Context::set('formValue', $member_info->user_id);
		}
		else
		{
			Context::set('identifier', 'email_address');
			Context::set('formValue', $member_info->email_address);
		}
		\MemberView::setMemberPageBrowserTitle(lang('cmd_modify_member_password'));
		// Set a template file
		$this->setTemplateFile('modify_password');
	}

	public function procSocialloginMemberModifyPassword()
	{
		$config = MemberModel::getMemberConfig();
		$vars = Context::getRequestVars();
		if (!$this->user->member_srl)
		{
			throw new \Rhymix\Framework\Exceptions\MustLogin;
		}

		if(trim($vars->password1 ?? '') !== trim($vars->password2 ?? ''))
		{
			throw new Exception('비밀번호가 서로 일치하지 않습니다.');
		}

		// Extract the necessary information in advance
		$password = trim($vars->password1 ?? '');

		// Get information of logged-in user
		$member_srl = $this->user->member_srl;

		if(($_SESSION['rechecked_password_step'] ?? '') !== 'VALIDATE_PASSWORD')
		{
			throw new \Rhymix\Framework\Exceptions\InvalidRequest;
		}

		// Execute insert or update depending on the value of member_srl
		$args = new \stdClass;
		$args->member_srl = $member_srl;
		$args->password = $password;
		$oMemberController = MemberController::getInstance();

		$output = $oMemberController->updateMemberPassword($args);
		if (!$output->toBool())
		{
			return $output;
		}

		// 다시 변경하려면 재인증하도록 재인증 상태 제거
		unset($_SESSION['rechecked_password_step'], $_SESSION['sociallogin_recheck_time']);

		// Log out all other sessions.
		if ($config->password_change_invalidate_other_sessions === 'Y')
		{
			\Rhymix\Framework\Session::destroyOtherSessions($member_srl);
		}

		// Insert auth log
		MemberController::insertAuthLog($member_srl, 'password_change', (object)['type' => 'modify']);

		// Clear cache and set session refresh flag
		MemberController::clearMemberCache($member_srl);
		$_SESSION['RHYMIX']['next_refresh'] = true;

		$oMemberController->add('member_srl', $member_srl);
		$oMemberController->setMessage('member.msg_password_changed');

		if (Context::get('success_return_url'))
		{
			$returnUrl = Context::get('success_return_url');
		}
		else
		{
			$returnUrl = getNotEncodedUrl('', 'mid', Context::get('mid'), 'act', 'dispMemberInfo');
		}
		$this->setRedirectUrl($returnUrl);
	}

	/**
	 * SNS 인증을 마친 회원의 탈퇴 확인 화면
	 */
	public function dispSocialloginMemberLeave()
	{
		if (!$this->user->isMember())
		{
			throw new \Rhymix\Framework\Exceptions\MustLogin;
		}

		if ((self::getConfig()->delete_member_forbid ?? '') === 'Y')
		{
			throw new \Rhymix\Framework\Exceptions\NotPermitted('msg_delete_member_forbidden');
		}

		// 인증하지 않았거나 만료되었으면 처음부터 다시 진행
		if (!UserModel::isLeaveVerified())
		{
			$this->setRedirectUrl(getNotEncodedUrl('', 'mid', self::getMemberMid(), 'act', 'dispMemberLeave'));
			return;
		}

		\MemberView::setMemberPageBrowserTitle(lang('sociallogin.delete_member_info'));
		$this->setTemplateFile('delete_member');
	}

	/**
	 * SNS 인증을 마친 회원의 탈퇴 처리 (비밀번호 확인을 제외하고 procMemberLeave와 동일)
	 */
	public function procSocialloginMemberLeave()
	{
		if (!$this->user->isMember())
		{
			throw new \Rhymix\Framework\Exceptions\MustLogin;
		}

		if ((self::getConfig()->delete_member_forbid ?? '') === 'Y')
		{
			throw new \Rhymix\Framework\Exceptions\NotPermitted('msg_delete_member_forbidden');
		}

		if (!UserModel::isLeaveVerified())
		{
			throw new Exception('msg_leave_auth_required');
		}

		$member_srl = $this->user->member_srl;
		$output = MemberController::getInstance()->deleteMember($member_srl);
		if (!$output->toBool())
		{
			return $output;
		}

		MemberController::insertAuthLog($member_srl, 'leave');
		executeQuery('member.deleteAutologin', ['member_srl' => $member_srl]);
		Session::logout();

		$this->setMessage('success_leaved');
		$this->setRedirectUrl(getNotEncodedUrl(''));
	}
}
