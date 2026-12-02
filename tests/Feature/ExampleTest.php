<?php

namespace Tests\Feature;

use App\Models\ContentEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_application_returns_a_successful_response(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $this->seed();

        $this->get('/')
            ->assertOk()
            ->assertSeeText('Exploring agentic development')
            ->assertSeeText('Pyesio')
            ->assertSeeText('Download résumé (PDF)');

        $resume = ContentEntry::query()->where('kind', 'resume')->firstOrFail();
        $this->get(route('showcase.asset', [$resume, $resume->publishedRevision, 'pdf']))
            ->assertOk()->assertDownload('William Galas Resume.pdf');
    }
}
