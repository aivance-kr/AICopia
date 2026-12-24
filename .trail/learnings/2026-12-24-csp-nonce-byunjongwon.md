---
title: "CSP nonce 정책은 먼저 보고 전용으로 내보내고, 실결제 확인 뒤에 강제한다"
author: Byunjongwon
date: 2026-12-24
branch: feature/csp-nonce
cost: { minutes: 28, tokens: 320043 }
id: l-1de76508
scope: repo
status: active
src: agent
touches:
  - app/Filters/SecurityHeadersFilter.php
  - tests/unit/SecurityHeadersFilterTest.php
---

## Decided
- GA4/GTM 도메인 허용과 인라인 스크립트 nonce 적용을 함께 하되 단계적으로 간다(사용자 선택). 기존 정책을 계속 강제하고 nonce 정책은 보고 전용으로 병행한다. PG 결제창은 외부 스크립트라 로컬에서 끝까지 검증할 수 없고, 바로 강제하면 결제가 막힐 수 있기 때문이다.
- PG사별 실결제를 확인하고 콘솔에 위반이 없을 때 강제로 바꾼다.
- 인라인 이벤트 속성은 nonce로 허용할 수 없어 공용 이벤트 위임 스크립트로 옮겼다.

## Tried and ruled out
- 한 헤더에 nonce와 'unsafe-inline'을 함께 넣기: 브라우저가 'unsafe-inline'을 무시해 곧바로 강제된다.
- Google 와일드카드 호스트: 와일드카드 금지 테스트에 걸려 정확한 호스트만 넣었다.
- 확인창 속성 이름으로 data-confirm: 프런트 모달이 이미 쓰는 이름이라 충돌한다.

## Watch out
- 위반 수집 서버가 없어 브라우저 콘솔에서만 보인다.
- GTM으로 다른 업체 태그를 넣으면 그 도메인도 허용해야 한다.
- 환경변수로 갈리는 정책 테스트는 개발자 .env 값에 흔들리므로 테스트에서 값을 비우고 시작한다.

In the code: `app/Filters/SecurityHeadersFilter.php`, `.env`의 `CSP_ENFORCE_NONCE`(기본 false), `app/Common.php`의 `csp_script_nonce()`, `public/js/actions.js`의 `data-confirm-native`, `tests/unit/SecurityHeadersFilterTest.php`
