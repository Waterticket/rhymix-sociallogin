/* SNS 가입 화면의 이메일 인증코드 발송 및 확인 */
document.addEventListener('DOMContentLoaded', function() {
	const area = document.querySelector('[data-email-code]');
	if (!area) {
		return;
	}

	const email = document.getElementById('email_address');
	const form = area.querySelector('[data-email-code-form]');
	const code = form.querySelector('input');
	const sendButton = area.querySelector('[data-email-code-send]');
	const confirmButton = area.querySelector('[data-email-code-confirm]');
	const message = document.querySelector('[data-email-code-message]');

	function request(button, act, params, callback) {
		button.disabled = true;
		window.exec_json('sociallogin.' + act, params, function(data) {
			button.disabled = false;
			message.textContent = data.message;
			callback(data);
		}, function() {
			button.disabled = false;
		});
	}

	sendButton.addEventListener('click', function() {
		if (!email.reportValidity()) {
			return;
		}
		request(sendButton, 'procSocialloginSendEmailCode', { email_address: email.value }, function() {
			form.hidden = false;
			code.value = '';
			code.focus();
		});
	});

	confirmButton.addEventListener('click', function() {
		request(confirmButton, 'procSocialloginConfirmEmailCode', { code: code.value }, function(data) {
			email.value = data.email_address;
			email.readOnly = true;
			area.hidden = true;
		});
	});

	// 엔터 키를 눌렀을 때 가입 양식이 제출되지 않도록 함
	code.addEventListener('keydown', function(event) {
		if (event.key === 'Enter') {
			event.preventDefault();
			confirmButton.click();
		}
	});
});
