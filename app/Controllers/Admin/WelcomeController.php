<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\SettingModel;

class WelcomeController extends BaseController
{
    private const array BOOL_KEYS = [
        'welcome_show_hero', 'welcome_show_categories', 'welcome_show_featured',
        'welcome_show_new', 'welcome_show_discount', 'welcome_show_bottom_banner',
    ];

    private const array VALUE_KEYS = [
        'store_homepage',
        'welcome_featured_title', 'welcome_featured_count',
        'welcome_new_title', 'welcome_new_count',
        'welcome_discount_title', 'welcome_discount_count',
    ];

    private readonly SettingModel $settingModel;

    public function __construct()
    {
        $this->settingModel = new SettingModel();
    }

    public function index(): string
    {
        $rows = $this->settingModel->where('group', 'welcome')->orderBy('id')->findAll();
        $cfg  = array_column($rows, null, 'key');

        return $this->render('admin/welcome/index', ['cfg' => $cfg]);
    }

    public function update(): \CodeIgniter\HTTP\RedirectResponse
    {
        // 이 화면의 키만 저장한다. 그대로 저장하면 메일·결제·AI 같은 다른 설정까지 바꿀 수 있다.
        $post = array_intersect_key(
            (array) $this->request->getPost(),
            array_flip([...self::BOOL_KEYS, ...self::VALUE_KEYS]),
        );

        foreach (self::BOOL_KEYS as $key) {
            $post[$key] ??= '0';
        }

        $this->settingModel->saveSettings($post, 'welcome');

        return redirect()->to('/admin/welcome')->with('success', 'Welcome 페이지 설정이 저장되었습니다.');
    }
}
