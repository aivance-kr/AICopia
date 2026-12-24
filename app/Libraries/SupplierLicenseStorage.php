<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * 매입처 사업자등록증 보관소.
 *
 * 웹에서 바로 열리지 않는 writable/private 에 두고 관리자 라우트로만 내보낸다.
 */
final readonly class SupplierLicenseStorage
{
    private const string STORED_PREFIX = 'private/suppliers/';
    private const string LEGACY_PREFIX = '/uploads/suppliers/';

    public function __construct(
        private string $directory = WRITEPATH . 'private/suppliers/',
        private string $legacyDirectory = FCPATH . 'uploads/suppliers/',
    ) {
    }

    /** @return string DB 에 저장할 경로 */
    public function store(UploadedFile $file): string
    {
        $this->ensureDirectory();
        $name = $file->getRandomName();
        $file->move($this->directory, $name);

        return self::STORED_PREFIX . $name;
    }

    /** DB 에 저장된 경로의 실제 파일. 아직 옮기지 않은 예전 위치도 찾는다. */
    public function resolve(?string $storedPath): ?string
    {
        $name = basename((string) $storedPath);
        if ($name === '') {
            return null;
        }

        foreach ([$this->directory, $this->legacyDirectory] as $directory) {
            if (is_file($directory . $name)) {
                return $directory . $name;
            }
        }

        return null;
    }

    public function delete(?string $storedPath): void
    {
        $path = $this->resolve($storedPath);
        if ($path !== null) {
            unlink($path);
        }
    }

    /**
     * 공개 폴더에 저장돼 있던 예전 파일을 옮긴다.
     *
     * 파일을 만든 웹 서버 계정으로 옮겨야 권한 문제가 없어 마이그레이션이 아니라
     * 관리자 매입처 목록을 열 때 실행한다. 옮길 것이 없으면 조회 한 번으로 끝난다.
     */
    public function moveLegacyFiles(): void
    {
        $table = db_connect()->table('suppliers');
        $rows  = $table->select('id, business_license_path')
            ->like('business_license_path', self::LEGACY_PREFIX, 'after')
            ->get()->getResultArray();

        foreach ($rows as $row) {
            $name = basename((string) $row['business_license_path']);

            try {
                if (is_file($this->legacyDirectory . $name)) {
                    $this->ensureDirectory();
                    rename($this->legacyDirectory . $name, $this->directory . $name);
                }
                if (is_file($this->directory . $name)) {
                    $table->where('id', $row['id'])->update(['business_license_path' => self::STORED_PREFIX . $name]);
                }
            } catch (\Throwable $e) {
                log_message('error', "사업자등록증 이동 실패: supplier_id={$row['id']} — " . $e->getMessage());
            }
        }
    }

    private function ensureDirectory(): void
    {
        if (! is_dir($this->directory)) {
            mkdir($this->directory, 0750, true);
        }
    }
}
