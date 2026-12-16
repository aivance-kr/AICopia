<form method="post" action="/inquiry/submit" class="needs-validation" novalidate>
    <?= csrf_field() ?>
    <?php // 스팸 방어: 허니팟(화면 밖 배치, 사람은 못 봄) + 렌더 시각 서명 토큰(3초 미만 제출 차단) ?>
    <div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
        <label>웹사이트 주소
            <input type="text" name="website_url" value="" tabindex="-1" autocomplete="off" aria-hidden="true">
        </label>
    </div>
    <input type="hidden" name="form_token" value="<?= esc($inquiryToken ?? '') ?>">
    <?php if (session()->has('errors')): ?>
    <div class="alert alert-danger">
        <?php foreach (session('errors') as $e): ?><div><?= esc($e) ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label">이름 <span class="text-danger">*</span></label>
            <input type="text" name="name" class="form-control" value="<?= old('name') ?>" required>
        </div>
        <div class="col-md-6">
            <label class="form-label">연락처</label>
            <input type="tel" name="phone" class="form-control" value="<?= old('phone') ?>" placeholder="010-0000-0000">
        </div>
        <div class="col-12">
            <label class="form-label">이메일 <span class="text-danger">*</span></label>
            <input type="email" name="email" class="form-control" value="<?= old('email') ?>" required>
        </div>
        <div class="col-12">
            <label class="form-label">제목</label>
            <input type="text" name="subject" class="form-control" value="<?= old('subject') ?>">
        </div>
        <div class="col-12">
            <label class="form-label">문의 내용 <span class="text-danger">*</span></label>
            <textarea name="message" class="form-control" rows="6" required><?= old('message') ?></textarea>
        </div>
        <div class="col-12">
            <button type="submit" class="btn btn-primary px-5">문의 보내기</button>
        </div>
    </div>
</form>
