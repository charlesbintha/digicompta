<?php

namespace Tests\Feature;

use App\Support\BackupArchive;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    public function test_backup_roundtrip_and_tamper_detection(): void
    {
        $dir = sys_get_temp_dir().'/digi-test-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            $plain = random_bytes(140000);
            file_put_contents($dir.'/plain', $plain);
            $key = random_bytes(32);
            BackupArchive::encrypt($dir.'/plain', $dir.'/encrypted', $key);
            BackupArchive::decrypt($dir.'/encrypted', $dir.'/restored', $key);
            $this->assertSame($plain, file_get_contents($dir.'/restored'));
            $bytes = file_get_contents($dir.'/encrypted');
            $bytes[70] = chr(ord($bytes[70]) ^ 1);
            file_put_contents($dir.'/tampered', $bytes);
            try {
                BackupArchive::decrypt($dir.'/tampered', $dir.'/invalid', $key);
                $this->fail('Tampering must fail');
            } catch (\RuntimeException $e) {
                $this->assertFileDoesNotExist($dir.'/invalid');
            }
            file_put_contents($dir.'/truncated', substr(file_get_contents($dir.'/encrypted'), 0, -21));
            try {
                BackupArchive::decrypt($dir.'/truncated', $dir.'/incomplete', $key);
                $this->fail('Truncation must fail');
            } catch (\RuntimeException $e) {
                $this->assertFileDoesNotExist($dir.'/incomplete');
            }
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_frontend_package_deploy_is_atomic_and_rejects_bad_hash(): void
    {
        $dir = sys_get_temp_dir().'/digi-ui-'.bin2hex(random_bytes(6));
        $originalPublic = public_path();
        mkdir($dir.'/public/build/assets', 0700, true);
        try {
            app()->usePublicPath($dir.'/public');
            file_put_contents(public_path('build/assets/app-new.js'), 'new js');
            file_put_contents(public_path('build/assets/app-new.css'), 'new css');
            $new = json_encode(['resources/js/app.jsx' => ['isEntry' => true, 'file' => 'assets/app-new.js', 'css' => ['assets/app-new.css']]]);
            file_put_contents(public_path('build/manifest.json'), $new);
            $this->artisan('digi:package-ui', ['directory' => $dir.'/package'])->assertExitCode(0);
            $hash = hash_file('sha256', $dir.'/package/release.json');
            file_put_contents(public_path('build/manifest.json'), 'old manifest');
            $this->artisan('digi:deploy-ui', ['directory' => $dir.'/package', '--sha256' => str_repeat('0', 64)])->assertExitCode(1);
            $this->assertSame('old manifest', file_get_contents(public_path('build/manifest.json')));
            $this->artisan('digi:deploy-ui', ['directory' => $dir.'/package', '--sha256' => $hash])->assertExitCode(0);
            $this->assertSame($new, file_get_contents(public_path('build/manifest.json')));
            $this->artisan('digi:deploy-ui', ['directory' => $dir.'/package', '--sha256' => $hash])->assertExitCode(0);
        } finally {
            app()->usePublicPath($originalPublic);
            File::deleteDirectory($dir);
        }
    }
}
