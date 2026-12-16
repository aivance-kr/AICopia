<?php

declare(strict_types=1);

namespace App\Controllers\Front;

use App\Controllers\BaseController;
use App\Libraries\InquirySpamGuard;
use App\Libraries\Mailer;
use App\Models\InquiryModel;
use App\Models\PageModel;

class PageController extends BaseController
{
    private const INQUIRY_SUCCESS_MESSAGE = '문의가 접수되었습니다. 빠른 시일 내에 답변드리겠습니다.';

    private readonly PageModel $pageModel;

    public function __construct()
    {
        $this->pageModel = new PageModel();
    }

    /**
     * 슬러그 기반 동적 페이지 라우팅
     * layout 값에 따라 다른 뷰 파일 렌더링
     */
    public function show(string $slug): string
    {
        $page = $this->pageModel->getBySlug($slug);

        if (! $page) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $viewFile = match ($page['layout']) {
            'contact' => 'pages/contact',
            'landing' => 'pages/landing',
            default   => 'pages/default',
        };

        // 문의 폼 시간 함정용 서명 토큰 (렌더 시각 HMAC)
        $extra = $page['layout'] === 'contact'
            ? ['inquiryToken' => InquirySpamGuard::create()->issueToken()]
            : [];

        return $this->render($viewFile, ['page' => $page] + $extra);
    }

    /**
     * 문의폼 처리
     */
    public function inquirySubmit(): \CodeIgniter\HTTP\RedirectResponse
    {
        $rules = [
            'name'    => 'required|max_length[100]',
            'email'   => 'required|valid_email',
            'message' => 'required|min_length[10]',
        ];

        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        // 스팸 판정은 DB insert·Slack·이메일·AI 분류 전에. 봇에게는 성공과 동일하게 응답한다.
        $spamReason = InquirySpamGuard::create()->judge(
            (array) $this->request->getPost(),
            $this->request->getIPAddress(),
        );
        if ($spamReason !== null) {
            // 사유 코드와 IP만 기록한다(개인정보 원문 금지).
            log_message('notice', 'inquiry spam blocked: reason={reason} ip={ip}', [
                'reason' => $spamReason,
                'ip'     => $this->request->getIPAddress(),
            ]);

            return redirect()->back()->with('success', self::INQUIRY_SUCCESS_MESSAGE);
        }

        $inquiryId = (int) new InquiryModel()->insert([
            'name'       => $this->request->getPost('name'),
            'email'      => $this->request->getPost('email'),
            'phone'      => $this->request->getPost('phone'),
            'subject'    => $this->request->getPost('subject'),
            'message'    => $this->request->getPost('message'),
            'ip_address' => $this->request->getIPAddress(),
        ]);

        // AI 자동 분류 (백그라운드 워커가 처리)
        \App\Libraries\AiProvider\InquiryClassifyHandler::enqueue($inquiryId);

        // 운영 채널 Slack 알림 (실패해도 접수에는 영향 없음)
        \App\Libraries\SlackInquiryNotifier::fromEnv('AICopia')->notify($inquiryId, [
            '이름'      => (string) $this->request->getPost('name'),
            '이메일'    => (string) $this->request->getPost('email'),
            '연락처'    => (string) $this->request->getPost('phone'),
            '제목'      => (string) $this->request->getPost('subject'),
            '접수 시각' => date('Y-m-d H:i:s'),
            '요청 IP'   => $this->request->getIPAddress(),
        ], (string) $this->request->getPost('message'), base_url('admin/inquiries/' . $inquiryId));

        // 관리자 이메일 발송 (설정에서 수신 이메일 읽기)
        $toEmail = $this->viewData['settings']['email'] ?? '';
        if ($toEmail) {
            new Mailer($this->viewData['settings'] ?? [])->sendInquiry($toEmail, [
                'name'    => $this->request->getPost('name'),
                'email'   => $this->request->getPost('email'),
                'phone'   => $this->request->getPost('phone'),
                'subject' => $this->request->getPost('subject'),
                'message' => $this->request->getPost('message'),
            ]);
        }

        return redirect()->back()->with('success', self::INQUIRY_SUCCESS_MESSAGE);
    }

}
