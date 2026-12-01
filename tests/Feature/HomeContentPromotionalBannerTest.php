<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HomeContentPromotionalBannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('home_contents');
        Schema::create('home_contents', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique()->default('home');
            $table->json('content');
            $table->string('updated_by', 64)->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('home_contents');

        parent::tearDown();
    }

    public function test_admin_can_save_up_to_five_promotional_banner_images(): void
    {
        $payload = $this->validHomeContent();
        $payload['promotionalBanner']['images'] = array_map(
            fn ($number) => [
                'id' => "banner-{$number}",
                'image' => "/storage/home/banner-{$number}.jpg",
            ],
            range(1, 5)
        );

        $this->actingAs(new User(['role' => 'ADMIN']))
            ->postJson('/api/admin/home-content', $payload)
            ->assertOk()
            ->assertJsonCount(5, 'promotionalBanner.images')
            ->assertJsonPath('promotionalBanner.images.4.image', '/storage/home/banner-5.jpg');

        $this->getJson('/api/home-content')
            ->assertOk()
            ->assertJsonCount(5, 'promotionalBanner.images');

        $withoutBanner = $this->validHomeContent();
        unset($withoutBanner['promotionalBanner']);
        $this->actingAs(new User(['role' => 'ADMIN']))
            ->postJson('/api/admin/home-content', $withoutBanner)
            ->assertOk()
            ->assertJsonCount(5, 'promotionalBanner.images');

        $payload['promotionalBanner']['images'][] = [
            'id' => 'banner-6',
            'image' => '/storage/home/banner-6.jpg',
        ];

        $this->actingAs(new User(['role' => 'ADMIN']))
            ->postJson('/api/admin/home-content', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotionalBanner.images');
    }

    private function validHomeContent(): array
    {
        return [
            'hero' => [
                'headline' => 'Care for every journey',
                'ctaLabel' => 'Book an appointment',
            ],
            'steps' => [
                ['id' => 'step-1', 'icon' => 'select', 'title' => 'Choose', 'text' => 'Choose a service.'],
            ],
            'services' => [
                ['id' => 'service-1', 'icon' => 'chat', 'title' => 'Psychotherapy', 'text' => 'Individual care.'],
            ],
            'faqs' => [
                ['id' => 'faq-1', 'q' => 'How do I book?', 'a' => 'Choose a service and schedule.'],
            ],
            'contact' => [
                'email' => 'clinic@example.test',
                'phone' => '09123456789',
                'address' => 'Pasig City',
            ],
            'promotionalBanner' => ['images' => []],
        ];
    }
}
