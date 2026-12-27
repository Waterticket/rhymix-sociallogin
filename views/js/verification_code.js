/* SNS 가입 화면의 이메일 및 전화번호 인증코드 발송과 확인 */
document.addEventListener('DOMContentLoaded', function() {
	function setup(name, fields, sendAct, confirmAct) {
		const area = document.querySelector('[data-' + name + '-code]');
		if (!area) {
			return;
		}

		const form = area.querySelector('[data-' + name + '-code-form]');
		const code = form.querySelector('input');
		const sendButton = area.querySelector('[data-' + name + '-code-send]');
		const confirmButton = area.querySelector('[data-' + name + '-code-confirm]');
		const message = document.querySelector('[data-' + name + '-code-message]');
		const inputs = fields.map(function(id) {
			return document.getElementById(id);
		}).filter(Boolean);
		let sent = {};

		// 다른 회원이 사용 중인 번호의 안내는 강조해서 표시
		function showMessage(text, isWarning) {
			message.textContent = text;
			message.classList.toggle('is-warning', isWarning);
		}

		// 안내한 번호를 고치면 더 이상 맞지 않는 안내이므로 제거
		inputs.forEach(function(input) {
			input.addEventListener('input', function() {
				if (message.classList.contains('is-warning')) {
					showMessage('', false);
				}
			});
		});

		function request(act, params, callback) {
			// 발송과 확인이 겹치면 이전 코드로 확인될 수 있으므로 함께 잠금
			sendButton.disabled = confirmButton.disabled = true;
			window.exec_json(act, Object.assign({}, params), function(data) {
				sendButton.disabled = confirmButton.disabled = false;
				showMessage(data.message, false);
				callback();
			}, function(data) {
				sendButton.disabled = confirmButton.disabled = false;
				if (message.dataset.inUseError && data.message === message.dataset.inUseError) {
					showMessage(message.dataset.inUseMessage, true);
					// 같은 내용의 알림창을 띄우지 않음
					return false;
				}
			});
		}

		sendButton.addEventListener('click', function() {
			const params = {};
			for (const input of inputs) {
				if (!input.reportValidity()) {
					return;
				}
				// 회원 모듈은 저장된 번호(숫자)와 그대로 비교하므로, 하이픈이 있으면 중복을 찾지 못함
				params[input.name] = input.type === 'tel' ? input.value.replace(/[^0-9]/g, '') : input.value;
			}
			request(sendAct, params, function() {
				sent = params;
				sendButton.textContent = sendButton.dataset.resend || sendButton.textContent;
				form.hidden = false;
				code.value = '';
				code.focus();
			});
		});

		confirmButton.addEventListener('click', function() {
			request(confirmAct, { code: code.value.trim() }, function() {
				// 코드를 받은 뒤 입력란을 고쳤더라도 실제로 인증한 값으로 되돌림
				inputs.forEach(function(input) {
					input.value = sent[input.name];
					if (input.tagName === 'SELECT') {
						input.style.display = 'none';
					} else {
						input.readOnly = true;
					}
				});
				// 스킨의 CSS가 hidden 속성보다 우선할 수 있으므로 제거
				area.remove();
			});
		});

		// 엔터 키를 눌렀을 때 가입 양식이 제출되지 않도록 함
		code.addEventListener('keydown', function(event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				if (!confirmButton.disabled) {
					confirmButton.click();
				}
			}
		});
	}

	setup('email', ['email_address'], 'sociallogin.procSocialloginSendEmailCode', 'sociallogin.procSocialloginConfirmEmailCode');
	setup('phone', ['phone_country', 'phone_number'], 'member.procMemberSendVerificationSMS', 'member.procMemberConfirmVerificationSMS');
});
