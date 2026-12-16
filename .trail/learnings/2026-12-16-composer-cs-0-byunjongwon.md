---
title: "워크트리에서 composer cs는 0파일을 검사해 통과처럼 보인다"
author: Byunjongwon
date: 2026-12-16
branch: feature/inquiry-spam-guard
cost: { minutes: 1, tokens: 1066 }
id: l-c1a1d5a2
scope: repo
status: active
src: agent
touches:
  - app/Libraries/InquirySpamGuard.php
---

## Decided
In a worktree, run cs with a temp config (ignoreVCSIgnored removed) on the changed files, because otherwise composer cs checks nothing and still passes.

## Watch out
The worktree sits under the gitignored .worktrees/, so composer cs ends with "Found 0 of 0 files" because every file counts as VCS-ignored. That is not a clean result.
The inquiry rate limit is keyed by IP+email as the issue specified, so a bot rotating emails slips past it. An IP-only bucket was deferred because it fails with false blocks for real users behind a shared NAT.

In the code: .php-cs-fixer.dist.php (`->ignoreVCSIgnored(true)`), app/Libraries/InquirySpamGuard.php (throttler key)
