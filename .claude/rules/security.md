# 보안 규칙

프로젝트 전역 보안 지침. 코드 작성·리뷰 시 반드시 준수한다.

## 핵심 원칙

- 입력은 `$this->request->getPost()` / `getGet()`로 받고, 처리 전 `$this->validate()`로 검증한다. `$_GET`·`$_POST` 직접 사용 금지.
- 뷰의 모든 출력은 `esc()`로 감싼다(HTML은 `esc($v, 'html')`). 뷰에서 `echo $변수` 직접 출력 금지.
- DB 접근은 Query Builder / 바인딩만 사용 — 문자열 연결 raw SQL 금지.
- 모든 POST/PUT/DELETE 폼에 `<?= csrf_field() ?>` 포함(아래 CSRF 예외 라우트 제외).
- 비밀번호는 `password_hash()`로 저장 — `md5()`/`sha1()` 금지. 비밀번호·토큰 등 민감 데이터는 JSON 응답·디버그 로그에서 제외.
- 시크릿·API키 하드코딩 금지 — `.env` + `env('KEY')` / Config 클래스 사용. `.env`는 절대 스테이징하지 말 것.
- 파일 업로드는 `$_FILES` 직접 처리 금지 — `FileUploader`/`ImageUploader`/`MediaUploader` 경유(확장자·MIME·용량 검증).
- 모델에는 `$allowedFields`를 반드시 명시 — 의도치 않은 mass assignment 방지.

## 안티패턴 (금지)

| 금지 | 이유 | 대신 |
|------|------|------|
| `$_GET`·`$_POST` 직접 사용 | 필터링 없는 원시 입력 | `$this->request->getPost()` / `getGet()` |
| SQL 문자열 직접 조합 | SQL Injection | Query Builder / 바인딩 |
| 뷰에서 `echo $변수` | XSS | `echo esc($변수)` (HTML은 `esc($v, 'html')`) |
| `md5()`/`sha1()`로 비밀번호 저장 | 취약한 해시 | `password_hash()` |
| 시크릿·API키 하드코딩 | 노출 위험 | `.env` + `env('KEY')` |
| CSRF 토큰 없이 POST 처리 | CSRF 공격 | `csrf_field()` (예외 라우트는 `Config/Filters.php`에 한정) |
| `$_FILES` 직접 처리 | 악성 파일 업로드 | `FileUploader`/`ImageUploader` 경유(확장자·MIME 검증) |
| `$db->query("... WHERE id = $id")` | SQL Injection | Query Builder / 바인딩 |
| `$allowedFields` 없는 Model | 의도치 않은 mass assignment | `$allowedFields` 명시 |

## CSRF 예외 라우트 (`Config/Filters.php`)

PG 서버 등 외부에서 CSRF 토큰 없이 POST가 들어오는 라우트만 제외한다. **예외 라우트를 무분별하게 추가하면 보호 구멍이 생기므로 아래로 한정한다.**

- `api/*`
- `payment/callback/*` (PG 서버 콜백)
- `board/image-upload`
- `admin/media/upload`

## CSP — 인라인 스크립트

헤더는 `SecurityHeadersFilter`가 만든다. 기본은 기존 정책(`'unsafe-inline'`)을 강제하고 nonce 정책을 `Content-Security-Policy-Report-Only`로 함께 보낸다. `.env`의 `CSP_ENFORCE_NONCE = true`면 nonce 정책만 강제한다. 두 정책을 한 헤더에 합치지 않는다 — nonce가 있으면 브라우저가 `'unsafe-inline'`을 무시한다.

- 인라인 스크립트는 `<script <?= csp_script_nonce() ?>>`로 연다.
- `onclick=` 같은 `on*` 속성과 `javascript:` 링크를 쓰지 않는다(nonce로 허용할 수 없다). JS가 만드는 HTML 문자열도 같다. `public/js/actions.js`를 쓴다.

| 필요한 동작 | 작성법 |
|------|--------|
| 클릭·변경·입력 | `data-action` / `data-action-change` / `data-action-input="함수명"` + `registerActions({ 함수명: 함수명 })` |
| 인자 전달 | `data-args="<?= esc(json_encode([$id]), 'attr') ?>"` — 함수는 `(...인자, el, event)`를 받는다 |
| 확인창 | `data-confirm-native="삭제하시겠습니까?"` (`data-confirm`은 프런트 `main.js`의 모달용) |
| 이미지 대체 | `data-fallback-src="/경로"` |

- 프런트 뷰는 `scripts` 섹션 맨 앞에서 `actions.js`를 불러온다(레이아웃을 바꾼 테마에서도 동작해야 한다). 관리자는 레이아웃이 불러온다.
- 외부 도메인은 필터에 정확한 호스트로 추가한다(와일드카드 금지).
- `SecurityHeadersFilterTest`가 뷰의 nonce 누락과 `on*` 속성을 검사한다.
