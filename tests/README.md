# 소셜 로그인 모듈 테스트

별도 도구 없이 PHP CLI와 빈 DB만 있으면 됩니다. 실제 SNS에는 접속하지 않습니다.

> **테스트는 회원 테이블을 비우고 설정을 바꿉니다.** 그래서 테스트가 직접 설치한 라이믹스에서만 실행되며,
> 이미 설치된 사이트나 비어 있지 않은 DB를 지정하면 아무것도 바꾸지 않고 중단합니다.

## 실행

라이믹스를 새로 받아 `modules/sociallogin`에 모듈을 넣고, 라이믹스 루트에서 실행합니다.

```bash
# 정적 검사 + 라이믹스 설치 + 전체 테스트 (CI와 같음)
SL_DB_HOST=127.0.0.1 SL_DB_USER=root SL_DB_PASS=root SL_DB_NAME=rhymix_test bash modules/sociallogin/tests/ci.sh

# 설치된 뒤에는 필요한 것만 실행할 수 있습니다
php modules/sociallogin/tests/run.php Unit          # 단위 테스트
php modules/sociallogin/tests/run.php Integration   # 통합 테스트
php modules/sociallogin/tests/run.php Oidc          # 파일 이름으로 고르기
```

종료 코드가 0이고 마지막 줄이 `SOCIALLOGIN_RESULT: PASS`여야 성공입니다.

| 환경 변수 | 기본값 |
|---|---|
| `SL_DB_HOST`, `SL_DB_PORT`, `SL_DB_USER`, `SL_DB_PASS`, `SL_DB_NAME`, `SL_DB_PREFIX` | `127.0.0.1`, `3306`, `root`, 없음, `rhymix_test`, `rx_` |
| `SL_CACHE` | `off` (라이믹스 기본 상태). `memcached`로 지정하면 `SL_CACHE_SERVER`(기본값 `memcached://127.0.0.1:11211`)를 사용합니다. |

GitHub에서는 push와 pull request마다 `.github/workflows/test.yml`이 PHP 8.1, 8.2, 8.3, 8.4, 8.5에서
`tests/ci.sh`를 캐시를 끈 상태와 memcached를 켠 상태로 한 번씩 실행합니다.

## 확인하는 것

단위 테스트는 클래스 하나의 입력과 출력을, 통합 테스트는 라이믹스의 회원·포인트·스팸필터 모듈과 DB를 거친 결과를 확인합니다.

| 파일 | 확인하는 것 |
|---|---|
| `Unit/ConfigTest` | 설정이 비어 있거나 알 수 없는 서비스가 들어 있어도 안전한가, 상태를 바꾸는 액션은 POST만 받는가 |
| `Unit/SocialLoginTest` | 외부 레이아웃에 공개한 메소드의 이름과 반환값이 유지되는가, 사용할 수 없는 서비스의 버튼을 숨기는가, Blade와 XE 템플릿에서 안내한 방법대로 출력되는가 |
| `Unit/TokenTest` | 토큰을 암호화해 되돌릴 수 있는가, 손상된 토큰을 빈 값으로 처리하는가 |
| `Unit/DriverTest` | Google·네이버·카카오·X의 인증 주소, 위조된 콜백, 사용자 취소와 오류의 구분, 비정상 응답, 인증되지 않은 이메일 |
| `Unit/AppleDriverTest` | 위조된 응답과 ID 토큰, 보관한 응답의 재사용, 키 파일이 없을 때의 처리 |
| `Unit/OidcProviderTest` | 위험한 설정값, Discovery와 JWKS 응답의 검증과 캐시, 시크릿 보관, 아이콘 업로드 |
| `Unit/OidcIdTokenTest` | 알고리즘·서명·발급자·대상·만료·nonce를 위조한 ID 토큰, 서명 키 교체 |
| `Unit/OidcDriverTest` | 토큰 재사용, 다른 사용자의 UserInfo, 프로필 값 정리, 내부망 주소의 프로필 이미지 |
| `Integration/InstallTest` | 설치와 업데이트가 데이터를 잃지 않는가, 새 인증 기록 테이블을 만들 때 예전 테이블을 그대로 두는가, 오래된 기록만 정리하는가 |
| `Integration/SignupTest` | 기존 회원의 이메일로 계정을 가로챌 수 없는가, 약관·필수 항목·캡챠를 건너뛸 수 없는가, 요청을 고쳐 SNS에서 받은 값을 바꿀 수 없는가 |
| `Integration/EmailCodeTest` | 이메일 인증번호의 시도 횟수, 만료, 재발송 제한 |
| `Integration/PhoneCodeTest` | 문자로 인증한 번호로만 가입되는가, 가입 시 전화번호 인증을 끄면 SNS에서 받은 번호를 인증된 것으로 처리하는가, 사용 중인 번호를 안내하는가, 회원 설정이 꺼져 있으면 적용되지 않는가 |
| `Integration/LoginTest` | 다른 회원으로 로그인되지 않는가, 차단된 회원과 위조·재사용된 콜백을 거부하는가, 서비스·결과·오류 코드를 기록하는가 |
| `Integration/GoogleOneTapTest` | 위조·재사용된 One Tap 토큰을 거부하는가, 기존 연결·가입 절차와 저장된 토큰을 그대로 유지하는가 |
| `Integration/AppleNotificationTest` | 위조된 Apple 계정 변경 알림을 거부하는가, 예전 알림으로 새 연결을 지울 수 없는가, 회원을 삭제하지 않는가 |
| `Integration/AccountTest` | 본인 확인 없이 연결·탈퇴·비밀번호 변경을 할 수 없는가, 마지막 로그인 수단을 지우지 않는가 |
| `Integration/AdminTest` | 서비스 저장·삭제, 연결 테스트가 회원 정보를 바꾸지 않는가, Apple 키 파일의 노출 검사, 대시보드의 통계와 점검, 인증 기록의 검색과 삭제, 예전 인증 기록 테이블 삭제 |
| `Integration/HttpFlowTest` | 웹서버에 실제 요청을 보내 가입부터 로그인까지 확인. CSRF, 관리자 권한, 세션 교체, Apple의 POST 응답, 화면 출력, 예전 인증 기록 테이블의 안내, 최근 로그인한 서비스의 쿠키 |

모든 테스트에서 다음도 함께 확인합니다.

- 모듈 코드에서 PHP 경고나 사용 중단 알림이 발생하면 실패합니다. (웹서버로 실행하는 `HttpFlowTest`의 서버 쪽은 제외)
- 테스트가 예상하지 않은 외부 요청이나 오류 기록이 있으면 실패합니다.

## 알려진 문제

아직 고치지 않은 문제는 `known_issues.php`에 적어 두고 통과로 처리합니다. 문제를 고치면 전체 테스트가 실패하면서
목록에서 지우라고 알려 줍니다. 이 저장소가 공개될 수 있으므로 **고치지 않은 보안 취약점은 적지 마세요.**
