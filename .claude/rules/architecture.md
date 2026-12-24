---
paths:
  - "app/**/*.php"
  - "tests/**/*.php"
---

## 아키텍처

### 타임존 규약 (DB는 UTC 저장 / 앱·화면은 KST)

**서버 자체 시계와 DB 저장값은 UTC, CI4 앱과 화면은 `Asia/Seoul`(KST, UTC+9).**

| 계층 | 타임존 | 비고 |
|------|--------|------|
| 서버 OS 시계(시스템 시각·크론·DB 서버) | **UTC** | 운영 서버는 UTC로 돌아간다 |
| CI4 앱 (`$appTimezone`) | **Asia/Seoul** | `Config/Registrar.php`의 `App()`에서 고정 |
| DB 커넥션 세션 타임존 | **+09:00** | `App\Database\MySQLiTimezone\Connection`이 연결 시 `SET time_zone` |
| DB 디스크 저장값 | **UTC** | 시각 컬럼은 전부 `TIMESTAMP` — MySQL이 자동 변환 |
| 앱이 주고받는 값·화면 출력·사용자 입력 | **Asia/Seoul** | `date()`·`strtotime()`·뷰 출력 모두 KST |

**핵심: 변환은 MySQL이 한다 — 애플리케이션 코드는 타임존을 신경 쓰지 않는다.**

`TIMESTAMP` 컬럼은 내부 저장이 항상 UTC이고, 읽고 쓸 때 커넥션 세션 타임존 기준으로 자동 변환된다. 세션이 `+09:00`으로 고정돼 있으므로:

```
PHP date() → KST 문자열 → [MySQL이 UTC로 변환] → 디스크에 UTC 저장
디스크의 UTC → [MySQL이 KST로 변환] → PHP가 KST 수신 → 뷰가 그대로 출력
```

```php
// ✅ 저장 — 평소대로 쓴다. MySQL이 UTC로 바꿔 저장한다.
$now = date('Y-m-d H:i:s');

// ✅ 표시 — 평소대로 쓴다. MySQL이 KST로 바꿔 돌려준다.
echo esc(date('Y년 n월 j일', strtotime($uc['expires_at'])));
```

**규칙**

- **새 시각 컬럼은 반드시 `TIMESTAMP`로 정의한다.** `DATETIME`은 타임존 변환을 받지 않아 그 컬럼만 KST로 저장되어 규약이 조용히 깨진다. `DatabaseTimezoneTest::testNoDatetimeColumnsRemainInSchema()`가 이를 잡는다.
  - 순수 날짜(생일, 프로모션 시작·종료일, 집계 기준일)는 시각이 아니므로 `DATE`를 그대로 쓴다.
- **`$appTimezone`은 `Config/Registrar.php`에서 관리한다.** `app/Config/App.php`는 gitignore라 배포·신규 서버에서 vendor 기본값 `UTC`로 복원된다 — 직접 고치면 사라진다.
- **`.env`에 `database.*.DBDriver`를 두지 않는다.** `.env`가 Registrar보다 우선하므로(`BaseConfig`가 `registerProperties()` 뒤에 `initEnvValue()` 실행) 그 줄이 있으면 표준 `MySQLi` 드라이버가 쓰여 세션 타임존이 걸리지 않는다. **로컬·CI·운영 각 `.env`에서 이 줄을 지워야 한다.**
- **PHP에서 UTC로 변환해 저장하지 않는다.** `Time::now('UTC')` 같은 값을 넣으면 MySQL이 그걸 다시 KST로 해석해 9시간 어긋난다. 이중 변환 금지.
- **비교·계산도 그대로** 한다. `NOW()`·`CURDATE()`도 세션이 `+09:00`이라 KST 기준이므로 PHP `date()`와 일관된다.

> ⚠️ **`TIMESTAMP` 상한은 2038-01-19**다. 그 이후 날짜(쿠폰 만료일 등)를 넣으면 에러가 난다.

전환 이력은 `2026-08-12-000001_ConvertDatetimeColumnsToTimestamp` 마이그레이션과 [설계 스펙](docs/superpowers/specs/2026-08-12-timezone-utc-storage-design.md) 참조.

### 테마 시스템

`ThemeView`(`app/Libraries/ThemeView.php`)가 CI4 기본 렌더러를 대체합니다(`Config/Services.php`에서 공유 렌더러로 연결). 뷰 탐색 순서:

1. `app/Views/themes/{active_theme}/{view}.php`
2. `app/Views/themes/default/{view}.php`
3. `app/Views/{view}.php` (관리자·콘텐츠 뷰 — 테마화 대상 아님)

활성 테마는 `settings.active_theme`에 저장(캐시)됩니다. 테마 추가는 `app/Views/themes/{name}/`와 `public/themes/{name}/`에 파일을 두고 `default`와 다른 부분만 오버라이드하면 됩니다. (설치용 테마 압축본 `dark.zip`, `spring.zip`, `violet.zip`은 `themes/` 아래에 있습니다.)

### BaseController — 전역 데이터 주입

모든 컨트롤러는 `BaseController`를 상속합니다. `initController()`가 매 요청마다 실행되어 `$this->viewData`에 다음을 주입합니다:

- `$settings` — 사이트 전역 키-값 설정 (캐시)
- `$menus` — 내비게이션 트리 (캐시)
- `$authUser` — 세션 기반 사용자 정보 (id, nickname, role, loggedIn)
- `$subLeftBanners` — 활성 사이드바 배너 (캐시, 관리자 라우트에서는 생략)
- `$activePopups` — 현재 URI에 해당하는 활성 팝업 (캐시)
- `$cartCount` — 장바구니 항목 수
- `$unreadInquiries` — 미확인 문의 수 (관리자 role 한정)

컨트롤러에서는 `$this->render('view/path', $extraData)`를 사용하세요. `$viewData`가 자동 병합됩니다.

### 컨트롤러

- `Controllers/Front/` — `Home`, `Shop`, `Cart`, `Order`, `Payment`, `MyPage`, `Promotion`, `Board`, `Page`, `Auth`, `SocialAuth`, `Seo`(robots.txt·sitemap.xml 동적 생성). (쿠폰은 프런트 전용 컨트롤러 없이 `Admin\Coupon`에서만 관리)
- `Controllers/Admin/` — `Dashboard`, `Product`, `Inventory`, `Order`, `Sales`, `Stats`, `Coupon`, `Point`, `Grade`, `Promotion`, `Supplier`, `Review`, `Qna`, `Inquiry`, `Notification`, `User`, `Banner`, `Popup`, `Menu`, `PageManager/PostManager`, `BoardManager`, `Media`, `Schedule`, `Setting`, `Welcome`.

일부 관리자 컨트롤러는 기본 CRUD 외에 다음 고급 기능을 포함한다:
- `Product` — 상품 복제·일괄 작업·엑셀 임포트/내보내기, 카테고리 관리(계층), 미분류 상품 정리, 이미지 배경 제거, 네이버 상품 검색/임포트, AI 보조(설명 생성·이미지 정보 추출·카테고리 추천).
- `Order` — 무통장입금 확인, 반품/교환 승인·거부, 주문 메모, **배송추적 일괄 업로드**(`tracking_upload`), **AI 이상주문 탐지**(`anomalies`, `OrderAnomalyService`).
- `OrderAttempt` — 결제 시도 추적(`order_attempts` 테이블). 결제창을 열고 이탈한 시도를 기록해 포인트 선점·환급 허수를 정리한다.
- `Inventory` — **AI 재입고 제안**(`suggestions`). `Sales` — AI 매출 분석 리포트. `Setting` — 탭 그룹: general/mail/theme/oauth/**api**.

> 화면·URL·작업 단위 사용 흐름은 [docs/manual.md](docs/manual.md)(고객+관리자 통합 매뉴얼) 참조.

### 인증 & 라우팅

- 인증 필터 별칭: `auth` → `App\Filters\AuthFilter`; 사용 예 `['filter' => 'auth:member']` / `['filter' => 'auth:admin']`.
- 전역 필터 `accountstate`(`AccountStateFilter`)가 요청마다 세션의 역할·활성·탈퇴 상태를 DB와 맞춘다 — `pwchange`보다 먼저 실행한다.
- 주문 상태를 바꾸는 `OrderModel` 메서드는 트랜잭션을 연 뒤 `lockOrder()`로 주문을 읽는다. 잠금 없이 읽으면 동시 요청이 포인트·재고를 중복 처리한다.
- 결제된 주문을 취소해도 PG 자동 환불은 하지 않는다. 결제행을 `paid`로 남겨 관리자 "환불 필요" 목록에 올리고, PG 취소 요청 또는 "환불 완료 처리"로 내린다.
- 비밀번호 시도 제한은 `App\Libraries\AttemptLimiter`를 쓴다. 리버스 프록시 뒤에서는 `App::$proxyIPs`를 설정해야 방문자별로 센다.
- 로그인 처리는 `SessionAccountGuard::start()`만 쓴다(세션 ID 재발급 + 비밀번호 표식). 본인이 비밀번호를 바꾸면 `passwordChanged()`를 호출한다 — 다른 기기의 세션은 끊긴다.
- 관리자가 입력한 외부 URL을 서버가 가져올 때는 `RemoteImageFetcher`처럼 IP를 확인하고 그 IP로만 접속한다. `curl_init($url)`에 입력값을 바로 넘기지 않는다.
- 공개하면 안 되는 파일은 `writable/private/`에 두고 권한이 걸린 라우트로 내보낸다(예: `SupplierLicenseStorage`). 이 폴더는 백업에 포함된다.
- API 키·비밀번호를 settings에 새로 추가하면 `SettingCipher::SECRET_KEYS`에도 넣는다. `.env`의 `encryption.key`로 암호화되며, `settings` 테이블을 직접 읽지 말고 `SettingModel`을 거친다.
- 엑셀 내보내기는 `StringValueBinder`를 지정해 사용자 입력이 수식이 되지 않게 한다.
- `StatsFilter`가 접속 로그를 기록합니다.
- 모든 `/admin/*` 라우트는 `auth:admin` 필요.
- 장바구니 조회/수정/삭제는 `auth:member` 필요. `cart/add`(POST)는 비회원도 가능(세션 장바구니).
- 동적 페이지 catch-all 라우트 `(:segment)` → `Front\PageController::show`는 `Routes.php`에서 **반드시 맨 마지막**에 위치해야 함.

### CSRF 예외 (`Config/Filters.php`)

PG 서버 등 외부에서 CSRF 토큰 없이 POST가 들어오는 라우트는 제외됩니다:
- `api/*`
- `payment/callback/*` (PG 서버 콜백)
- `board/image-upload`
- `admin/media/upload`

### PG 결제 레이어

`PGInterface`는 `buildPaymentParams()`, `confirm()`, `cancel()`를 정의합니다. `PGFactory::create(string $provider)`가 어댑터를 해석합니다. 키는 `Config/PG.php`에 있고 모두 `.env`에서 읽습니다.

| Provider 키 | 어댑터 | PG |
|-------------|--------|----|
| `bank_transfer` | `BankTransferAdapter` | 무통장입금 |
| `toss` | `TossPaymentsAdapter` | 토스페이먼츠 |
| `inicis` | `InicisAdapter` | KG이니시스 |
| `nicepay` | `NicePayAdapter` | 나이스페이 |
| `kakaopay` | `KakaoPayAdapter` | 카카오페이 |
| `naverpay` | `NaverPayAdapter` | 네이버페이 |
| `payco` | `PaycoAdapter` | PAYCO |

### 재고 관리

**원칙: 재고는 PG 성공 콜백(또는 관리자 무통장입금 확인) 시점에만 차감합니다. 장바구니 담기 시점에는 절대 차감하지 않습니다.**

`OrderModel::confirmPaid()` / `confirmBankTransfer()`는 트랜잭션 안에서 2단계 동시성 가드를 사용합니다:
1. `SELECT stock ... FOR UPDATE` — 행 단위 잠금
2. `UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?` — 조건부 업데이트. 영향 행 0이면 롤백

`payments.pg_tid`에 UNIQUE 제약이 있어 중복 PG 콜백은 조용히 거부됩니다. 조정 내역은 `stock_logs`에 감사 기록됩니다.

주문 상태 흐름(단방향, `OrderModel::updateStatus()`에서 강제):
```
pending → [PG 결제] → paid → preparing → shipped → delivered
pending → [무통장입금] → awaiting_payment → [관리자 확인] → paid
pending (30분 내 미확인) → expired                          (재고 미점유)
paid/preparing → cancelled                                  (재고 복원)
refund_requested → refunded

delivered → [회원, 7일 이내] → return_requested
    → [관리자 승인] → return_approved → [환불 확정] → refunded
    → [관리자 거부] → delivered

delivered → exchange_requested
    → [관리자 승인] → exchange_approved → exchange_completed
```
`delivered_at`은 `delivered` 전환 시 설정됩니다. 반품/교환 기간은 `delivered_at` 기준 7일(null은 레거시 주문으로 항상 허용).

### AI 운영 레이어

AI 기능은 `AiProviderInterface`(`app/Libraries/AiProvider/`)를 통해 동작하며 다음을 제공합니다:
`suggestCategories`, `generateDescription`, `generateQnaAnswer`, `summarizeReviews`, `classifyInquiry`, `generateInquiryReply`, `generateSalesReport`, `generateRestockMessage`, `expandSearchQuery`.

- **Provider 선택**: `settings['ai_provider']` (없으면 `env('AI_PROVIDER', 'groq')`). 지원: `groq`(`GroqProvider`), `claude`(`ClaudeProvider`), `openrouter`(`OpenRouterProvider extends GroqProvider`). API 키는 설정값 우선, 그다음 env(`GROQ_API_KEY`, `OPENROUTER_API_KEY` 등).
- **비동기 잡**: 오래 걸리는 AI 작업은 `ai_jobs` 테이블에 큐잉되고 `php spark ai:work`(→ `AiJobRunner`)가 처리합니다. 등록 핸들러: `review_summary`(`ReviewSummaryHandler`), `inquiry_classify`(`InquiryClassifyHandler`). `AiCache`가 결과를 메모이즈하고, `AiPrompts`가 프롬프트 템플릿을 보관합니다.
- **상위 서비스**(`app/Libraries/`): `AiCategoryAdvisor`, `RecommendationService`, `SemanticSearchService`, `RestockSuggestionService`, `OrderAnomalyService`, `NaverShoppingProvider`, `SeoHelper`.

### 회원 등급 / 쿠폰 / 포인트 시스템

- `GradeService` — 등급 티어 및 승급(`grades:upgrade`가 재계산; `AddGradeSystem` 마이그레이션).
- `CouponService` — 쿠폰 발급/사용(`coupons`, `user_coupons`); 생일 쿠폰은 `coupons:birthday`.
- 포인트 — `point_logs`(earn/use/refund/cancel/admin), `users.point_balance`.

### 소셜 로그인 (OAuth)

`AbstractOAuthProvider` 베이스에 `GoogleProvider`, `NaverProvider`, `KakaoProvider`. `OAuthFactory::create(string $provider)`가 provider를 해석합니다. 키는 `Config/OAuth.php`(및 `Config/Naver.php`)에 있고 `.env`에서 읽습니다.

### 파일 업로드

| 클래스 | 용도 |
|--------|------|
| `FileUploader` | 게시판 첨부 — 확장자 화이트리스트, 최대 10MB, 랜덤 hex 파일명 |
| `ImageUploader` | 배너/팝업/상품 이미지 — 이미지 전용, 용량 제한 |
| `MediaUploader` | 관리자 미디어 라이브러리 — 드래그앤드롭, 경로를 `media` 테이블에 저장 |

### 캐싱 전략

CI4 파일 캐시를 다음에 사용합니다:
- `site_settings` — 전체 설정 키-값 맵 (`SettingModel`)
- `nav_menus` — 메뉴 트리 (`MenuModel`)
- `active_banners_{position}` — 포지션별 배너 (`BannerModel`)
- `active_popups` — 활성 팝업 + 페이지 URL 매핑 (`PopupModel`)

모델 콜백(`afterInsert/Update/Delete`)이 관리자 쓰기 시 해당 캐시 키를 무효화합니다. 배너/팝업 만료는 캐시된 데이터에 대해 PHP에서 확인하므로 시간 기반 캐시 무효화가 필요 없습니다.

### DB 스키마 요약

```
users                — 회원/관리자 role, 소셜 로그인 필드, 등급, point_balance, withdrawn_at
withdrawn_users      — 탈퇴회원 개인정보 스냅샷 (보관기간 경과 시 개인정보 컬럼만 NULL 파기)
settings             — 키-값 사이트 설정 (active_theme, ai_provider, smtp, schedule_* 등)
menus                — 2단계 내비게이션 트리
pages                — slug 기반 동적 페이지
boards / posts / post_files / post_comments   — 게시판 시스템
inquiries            — 문의 폼 (+ AI triage 컬럼)
banners / popups / popup_pages                — 마케팅 오버레이
media                — 미디어 라이브러리
categories           — 상품 카테고리 (parent_id 계층)
products             — price, discount_price, stock, status, shipping_*, supplier_fk, is_featured
product_images       — 상품별 다중 이미지, is_primary 플래그
product_options / product_skus                — 옵션 조합 & SKU
product_addons       — 상품 추가옵션(별매 부가상품)
product_reviews      — 리뷰 (is_hidden, is_negative); AI 요약
product_qnas         — 상품 Q&A
cart_items           — user_id 또는 session_id (비회원 장바구니)
wishlists            — 회원별 찜 상품
orders               — 헤더, status, 배송 스냅샷, delivered_at, 반품/교환 필드
order_items          — 주문 시점 상품 스냅샷
order_status_logs    — 상태 변경 감사 (admin/member/system)
order_memos          — 관리자 내부 메모
order_attempts       — 결제 시도 추적(결제창 이탈 시 포인트 선점·환급 허수 정리)
exchange_items       — 교환 라인 아이템
shipping_addresses   — 회원별 저장 주소
payments             — pg_tid UNIQUE, PG 원응답 JSON 저장
stock_logs           — 재고 조정 감사
restock_alerts       — 재입고 알림 요청
coupons / user_coupons                         — 쿠폰 시스템
point_logs           — 포인트 적립/사용/환불/취소
promotions           — 프로모션 캠페인
suppliers            — 공급사/사업자 정보
access_logs / access_log_summaries             — 방문자 분석
ai_jobs              — 비동기 AI 잡 큐
```
