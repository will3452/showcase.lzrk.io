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
            ->assertSeeText('I build software that solves real problems')
            ->assertSeeText('Full-stack development, systems architecture, and hands-on work with coding agents.')
            ->assertSeeText('I review the diff, run the tests, and try the affected workflow myself before merging.')
            ->assertSeeText('Pyesio')
            ->assertSeeText('Download résumé (PDF)');

        $resume = ContentEntry::query()->where('kind', 'resume')->firstOrFail();
        $this->get(route('showcase.asset', [$resume, $resume->publishedRevision, 'pdf']))
            ->assertOk()->assertDownload('William Galas Resume.pdf');
    }
}
