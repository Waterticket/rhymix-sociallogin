/* Google One Tap */
(function() {
	const element = document.getElementById('sociallogin_google_one_tap');
	// 다른 페이지 안에 삽입된 화면에는 표시하지 않음
	if (!element || window.top !== window.self) {
		return;
	}
	const config = JSON.parse(element.textContent);

	function login(response) {
		exec_json('sociallogin.procSocialloginGoogleOneTap', {
			credential: response.credential,
			current_mid: config.mid
		}, function(data) {
			const url = data.redirect_url || config.return_url;
			if (url) {
				window.location.href = url;
			} else {
				window.location.reload();
			}
		});
	}

	const script = document.createElement('script');
	script.src = 'https://accounts.google.com/gsi/client';
	script.async = true;
	script.addEventListener('load', function() {
		exec_json('sociallogin.procSocialloginGoogleOneTapNonce', {}, function(data) {
			google.accounts.id.initialize({
				client_id: config.client_id,
				nonce: data.nonce,
				callback: login,
				auto_select: false,
				context: 'signin',
				itp_support: true
			});
			google.accounts.id.prompt();
		}, function() {
			// 방문자가 요청한 동작이 아니므로 실패해도 오류를 표시하지 않음
			return false;
		});
	});
	document.head.appendChild(script);
})();
