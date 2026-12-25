---
title: "로컬 테스트를 다른 DB 로 돌리려면 환경변수를 셸에서 넘기지 말고 PHP 시작 때 넣는다"
author: Byunjongwon
date: 2026-12-25
branch: feature/demo-docker
cost: { minutes: 1, tokens: 60897 }
id: l-c3a5416a
scope: repo
status: active
src: agent
touches:
  - app/Commands/DemoAccountCommand.php
  - tests/bootstrap.php
---

## Decided
임시 DB 로 마이그레이션·테스트를 돌릴 때는 PHP 의 auto_prepend_file 에서 접속 값을 $_ENV·$_SERVER·putenv 에 모두 넣는다. `.env` 는 이미 채워진 값을 덮지 않기 때문이다(because).

## Tried and ruled out
`env database.default.database=... php spark migrate` 처럼 셸에서 넘기면 조용히 `.env` 의 개발 DB 로 붙었다. CLI 의 $_ENV 가 비어 있어 `.env` 값이 이기기 때문이다.

## Watch out
migrate 전에 실제로 붙은 DB 이름을 먼저 조회한다. 데모 계정 회수는 그 DB 의 모든 사용자를 비활성화하므로 개발 DB 에서 돌리면 안 된다. 그렇지 않으면 로컬 로그인이 모두 막힌다.
In the code: `app/Commands/DemoAccountCommand.php`, `tests/bootstrap.php`, PHP_INI_SCAN_DIR 로 auto_prepend_file 을 지정한다.
