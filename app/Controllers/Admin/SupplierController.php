<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\SupplierLicenseStorage;

class SupplierController extends BaseController
{
    private readonly SupplierLicenseStorage $licenses;

    public function __construct()
    {
        $this->licenses = new SupplierLicenseStorage();
    }

    public function index(): string
    {
        $this->licenses->moveLegacyFiles();

        $db        = \Config\Database::connect();
        $suppliers = $db->table('suppliers')->orderBy('name', 'ASC')->get()->getResultArray();

        return $this->render('admin/suppliers/list', ['suppliers' => $suppliers]);
    }

    public function create(): string
    {
        return $this->render('admin/suppliers/form', ['supplier' => null]);
    }

    public function store(): \CodeIgniter\HTTP\RedirectResponse
    {
        if (! $this->validate($this->rules())) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $data         = $this->collectData();
        $fileUploaded = $this->hasLicenseFile();
        $path         = $this->uploadLicense();

        if ($fileUploaded && $path === null) {
            return redirect()->back()->withInput()
                ->with('errors', ['business_license' => '허용되지 않는 파일 형식 또는 크기입니다. (PDF, JPG, PNG / 5MB 이하)']);
        }
        if ($path !== null) {
            $data['business_license_path'] = $path;
        }

        \Config\Database::connect()->table('suppliers')->insert($data + [
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return redirect()->to('/admin/suppliers')->with('success', '매입처가 등록되었습니다.');
    }

    public function edit(int $id): \CodeIgniter\HTTP\RedirectResponse|string
    {
        $db       = \Config\Database::connect();
        $supplier = $db->table('suppliers')->where('id', $id)->get()->getRowArray();
        if (! $supplier) {
            return redirect()->to('/admin/suppliers')->with('error', '매입처를 찾을 수 없습니다.');
        }
        return $this->render('admin/suppliers/form', ['supplier' => $supplier]);
    }

    public function update(int $id): \CodeIgniter\HTTP\RedirectResponse
    {
        $db       = \Config\Database::connect();
        $supplier = $db->table('suppliers')->where('id', $id)->get()->getRowArray();
        if (! $supplier) {
            return redirect()->to('/admin/suppliers')->with('error', '매입처를 찾을 수 없습니다.');
        }

        if (! $this->validate($this->rules())) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $data         = $this->collectData();
        $fileUploaded = $this->hasLicenseFile();
        $path         = $this->uploadLicense();

        if ($fileUploaded && $path === null) {
            return redirect()->back()->withInput()
                ->with('errors', ['business_license' => '허용되지 않는 파일 형식 또는 크기입니다. (PDF, JPG, PNG / 5MB 이하)']);
        }
        if ($path !== null) {
            // 기존 파일 삭제
            $this->licenses->delete($supplier['business_license_path']);
            $data['business_license_path'] = $path;
        }

        $db->table('suppliers')->where('id', $id)->update($data + ['updated_at' => date('Y-m-d H:i:s')]);

        return redirect()->to('/admin/suppliers')->with('success', '저장되었습니다.');
    }

    public function delete(int $id): \CodeIgniter\HTTP\RedirectResponse
    {
        $db       = \Config\Database::connect();
        $supplier = $db->table('suppliers')->where('id', $id)->get()->getRowArray();
        if ($supplier) {
            $this->licenses->delete($supplier['business_license_path']);
        }
        $db->table('products')->where('supplier_id', $id)->update(['supplier_id' => null]);
        $db->table('suppliers')->where('id', $id)->delete();

        return redirect()->to('/admin/suppliers')->with('success', '삭제되었습니다.');
    }

    /** GET /admin/suppliers/{id}/license — 사업자등록증 열람 */
    public function license(int $id): \CodeIgniter\HTTP\ResponseInterface
    {
        $supplier = \Config\Database::connect()->table('suppliers')
            ->select('business_license_path')->where('id', $id)->get()->getRowArray();
        $path = $this->licenses->resolve($supplier['business_license_path'] ?? null);

        if ($path === null) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        $mime = mime_content_type($path) ?: 'application/octet-stream';
        // 이미지만 바로 보여 주고 PDF 는 내려받게 한다(CSP 의 object-src 'none' 이 뷰어를 막을 수 있다).
        $disposition = str_starts_with($mime, 'image/') ? 'inline' : 'attachment';

        return $this->response
            ->setContentType($mime, '')
            ->setHeader('Content-Disposition', $disposition . '; filename="license-' . $id . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setBody((string) file_get_contents($path));
    }

    // ── private ──────────────────────────────────────────────────────────────

    /** @return array<string, string> */
    private function rules(): array
    {
        return [
            'name'           => 'required|max_length[100]',
            'business_no'    => 'required|max_length[20]',
            'contact_person' => 'required|max_length[50]',
            'phone'          => 'required|max_length[30]',
            'email'          => 'required|valid_email|max_length[100]',
        ];
    }

    /** @return array<string, mixed> */
    private function collectData(): array
    {
        return [
            'name'           => trim($this->request->getPost('name') ?? ''),
            'business_no'    => trim($this->request->getPost('business_no') ?? '') ?: null,
            'contact_person' => trim($this->request->getPost('contact_person') ?? ''),
            'phone'          => trim($this->request->getPost('phone') ?? ''),
            'email'          => trim($this->request->getPost('email') ?? ''),
            'memo'           => trim($this->request->getPost('memo') ?? '') ?: null,
        ];
    }

    /** 사업자등록증 파일이 실제로 전송됐는지 여부 */
    private function hasLicenseFile(): bool
    {
        $file = $this->request->getFile('business_license');
        return $file && $file->isValid() && ! $file->hasMoved();
    }

    /** 사업자등록증 파일 업로드. 업로드된 파일이 없으면 null 반환. */
    private function uploadLicense(): ?string
    {
        $file = $this->request->getFile('business_license');
        if (! $file || ! $file->isValid() || $file->hasMoved()) {
            return null;
        }

        $allowed = ['application/pdf', 'image/jpeg', 'image/png'];
        if (! in_array($file->getMimeType(), $allowed, true)) {
            return null;
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            return null;
        }

        return $this->licenses->store($file);
    }
}
