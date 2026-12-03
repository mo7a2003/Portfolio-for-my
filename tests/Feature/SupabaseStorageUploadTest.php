<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Certificate;
use App\Models\Profile;
use App\Models\Project;
use App\Models\Skill;
use App\Models\User;
use App\Services\SupabaseStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SupabaseStorageUploadTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::factory()->create([
            'email' => 'supabase-admin@test.dev',
            'password' => bcrypt('password123'),
        ]);

        $this->token = $this->adminUser->createToken('test-token')->plainTextToken;

        Profile::create([
            'full_name' => 'Mohammed Alhwaiti',
            'title' => 'Front-End & 3D Web Developer',
            'bio' => 'Portfolio profile for storage testing.',
            'email' => 'mohamhwaty@gmail.com',
            'availability_status' => 'available',
        ]);
    }

    public function test_media_upload_sends_request_to_supabase_storage_and_returns_permanent_https_url(): void
    {
        config([
            'services.supabase.url' => 'https://orkrecmafwfnymnyxnzv.supabase.co/rest/v1/',
            'services.supabase.service_key' => 'test-service-role-key',
            'services.supabase.bucket' => 'portfolio-media',
        ]);

        Http::fake([
            'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/portfolio-media/*' => Http::response([
                'Key' => 'portfolio-media/projects/uploaded.png',
            ], 200),
        ]);

        $imageFile = UploadedFile::fake()->image('demo-cover.png', 800, 600);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/media/upload', [
                'image' => $imageFile,
                'folder' => 'projects',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $publicUrl = (string) $response->json('url');
        $path = (string) $response->json('path');

        $this->assertStringStartsWith(
            'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/public/portfolio-media/projects/',
            $publicUrl
        );
        $this->assertStringStartsWith('projects/', $path);
        $this->assertStringEndsWith('.png', $publicUrl);
        $this->assertSame($publicUrl, $response->json('data.url'));

        Http::assertSent(function (Request $request) use ($path): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/portfolio-media/'.$path
                && $request->hasHeader('Authorization', 'Bearer test-service-role-key')
                && $request->hasHeader('apikey', 'test-service-role-key')
                && $request->hasHeader('x-upsert', 'true')
                && str_starts_with((string) $request->header('Content-Type')[0], 'image/');
        });
    }

    public function test_all_controllers_upload_to_supabase_preserve_https_urls_and_delete_replaced_objects(): void
    {
        config([
            'services.supabase.url' => 'https://orkrecmafwfnymnyxnzv.supabase.co',
            'services.supabase.service_key' => 'test-service-role-key',
            'services.supabase.bucket' => 'portfolio-media',
        ]);

        Http::fake([
            'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/portfolio-media/*' => Http::response([
                'message' => 'ok',
            ], 200),
        ]);

        $expectedPrefix = 'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/public/portfolio-media/';

        // 1. Project create + replace image (triggers delete of old Supabase object)
        $projectCreate = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/projects', [
                'title' => 'Cloud Portfolio Project',
                'description' => 'Project with permanent Supabase Storage cover.',
                'image' => UploadedFile::fake()->image('project-v1.png'),
            ]);

        $projectCreate->assertStatus(201);
        $projectId = $projectCreate->json('data.id');
        $firstProjectUrl = (string) $projectCreate->json('data.image');
        $this->assertStringStartsWith($expectedPrefix.'projects/', $firstProjectUrl);
        $this->assertSame($firstProjectUrl, Project::find($projectId)->image);
        $this->assertSame($firstProjectUrl, Project::formatPublicUrl($firstProjectUrl));

        $projectUpdate = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/projects/'.$projectId, [
                'title' => 'Cloud Portfolio Project v2',
                'description' => 'Updated cover.',
                'image' => UploadedFile::fake()->image('project-v2.png'),
            ]);

        $projectUpdate->assertStatus(200);
        $secondProjectUrl = (string) $projectUpdate->json('data.image');
        $this->assertStringStartsWith($expectedPrefix.'projects/', $secondProjectUrl);
        $this->assertNotSame($firstProjectUrl, $secondProjectUrl);

        $firstObjectPath = substr($firstProjectUrl, strlen($expectedPrefix));
        Http::assertSent(function (Request $request) use ($firstObjectPath): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/portfolio-media/'.$firstObjectPath
                && $request->hasHeader('Authorization', 'Bearer test-service-role-key')
                && $request->hasHeader('apikey', 'test-service-role-key');
        });

        // 2. Certificate upload
        $certCreate = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/certificates', [
                'title' => 'Anan Cloud Certificate',
                'issuer' => 'UCAS',
                'description' => 'Award certificate.',
                'image' => UploadedFile::fake()->image('cert.png'),
            ]);

        $certCreate->assertStatus(201);
        $certUrl = (string) $certCreate->json('data.image');
        $this->assertStringStartsWith($expectedPrefix.'certificates/', $certUrl);
        $this->assertSame($certUrl, Certificate::formatPublicUrl($certUrl));

        // 3. Profile avatar upload
        $profileUpdate = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/profile', [
                '_method' => 'PUT',
                'full_name' => 'Mohammed Alhwaiti',
                'title' => 'Senior Front-End Developer',
                'bio' => 'Updated bio.',
                'email' => 'mohamhwaty@gmail.com',
                'avatar' => UploadedFile::fake()->image('avatar.png'),
            ]);

        $profileUpdate->assertStatus(200);
        $avatarUrl = (string) $profileUpdate->json('data.avatar_url');
        $this->assertStringStartsWith($expectedPrefix.'profiles/', $avatarUrl);
        $this->assertSame($avatarUrl, $profileUpdate->json('data.portrait'));
        $this->assertSame($avatarUrl, $profileUpdate->json('data.portrait_url'));
        $this->assertSame($avatarUrl, $profileUpdate->json('data.portrait_image'));
        $this->assertSame($avatarUrl, Profile::formatPublicUrl($avatarUrl));

        // 4. Skill image upload
        $skillCreate = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/skills', [
                'name' => 'Supabase',
                'category' => 'Backend',
                'proficiency_level' => 92,
                'image' => UploadedFile::fake()->image('supabase-icon.png'),
            ]);

        $skillCreate->assertStatus(201);
        $skillUrl = (string) $skillCreate->json('data.image');
        $this->assertStringStartsWith($expectedPrefix.'skills/', $skillUrl);
        $this->assertSame($skillUrl, Skill::formatPublicUrl($skillUrl));

        // 5. Article cover upload
        $articleCreate = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/articles', [
                'title' => 'Persistent Media with Supabase Storage',
                'excerpt' => 'Short summary.',
                'content' => 'Full technical walkthrough.',
                'image' => UploadedFile::fake()->image('article-cover.png'),
            ]);

        $articleCreate->assertStatus(201);
        $articleUrl = (string) $articleCreate->json('data.image');
        $this->assertStringStartsWith($expectedPrefix.'articles/', $articleUrl);
        $this->assertSame($articleUrl, Article::formatPublicUrl($articleUrl));
    }

    public function test_delete_by_public_url_ignores_foreign_urls_and_handles_errors_silently(): void
    {
        config([
            'services.supabase.url' => 'https://orkrecmafwfnymnyxnzv.supabase.co',
            'services.supabase.service_key' => 'test-service-role-key',
            'services.supabase.bucket' => 'portfolio-media',
        ]);

        Http::fake([
            'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/portfolio-media/*' => Http::response([
                'error' => 'Object not found',
            ], 500),
        ]);

        // Unrelated external URL and different bucket must not trigger HTTP DELETE
        $this->assertFalse(SupabaseStorageService::deleteByPublicUrl('https://example.com/image.png'));
        $this->assertFalse(
            SupabaseStorageService::deleteByPublicUrl(
                'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/public/other-bucket/projects/test.png'
            )
        );
        Http::assertNothingSent();

        // Managed bucket URL with 500 failure must return false silently without throwing
        $result = SupabaseStorageService::deleteByPublicUrl(
            'https://orkrecmafwfnymnyxnzv.supabase.co/storage/v1/object/public/portfolio-media/projects/missing.png'
        );
        $this->assertFalse($result);
    }

    public function test_falls_back_to_local_public_storage_when_supabase_env_is_empty(): void
    {
        Storage::fake('public');
        Http::fake();

        config([
            'services.supabase.url' => '',
            'services.supabase.service_key' => '',
            'services.supabase.bucket' => 'portfolio-media',
        ]);

        $imageFile = UploadedFile::fake()->image('local-fallback.png');

        $response = $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->post('/api/admin/media/upload', [
                'image' => $imageFile,
                'folder' => 'uploads',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $path = (string) $response->json('path');
        $url = (string) $response->json('url');

        $this->assertStringContainsString('/storage/uploads/', $url);
        Storage::disk('public')->assertExists($path);
        Http::assertNothingSent();
    }
}
