<?php

use Illuminate\Support\Facades\Blade;

const BOOST_ROOT = __DIR__.'/../../resources/boost';

test('the guideline exists and names the skill', function () {
    $guideline = (string) file_get_contents(BOOST_ROOT.'/guidelines/core.blade.php');

    expect($guideline)->toContain('pharaonic/laravel-uploader')
        ->and($guideline)->toContain('uploader-development')
        ->and(substr_count($guideline, '@verbatim'))->toBe(substr_count($guideline, '@endverbatim'), 'Every code snippet is wrapped in @verbatim.');
});

test('every skill has frontmatter matching its folder', function () {
    $skills = glob(BOOST_ROOT.'/skills/*/SKILL.md') ?: [];
    expect($skills)->not->toBe([]);

    foreach ($skills as $path) {
        $contents = (string) file_get_contents($path);
        expect(preg_match('/\A---\n(.*?)\n---\n/s', $contents, $match))->toBe(1, $path.' starts with YAML frontmatter.');

        $fields = [];

        foreach (explode("\n", $match[1]) as $line) {
            if (preg_match('/^([a-z]+):\s*(.+)$/', $line, $field) === 1) {
                $fields[$field[1]] = $field[2];
            }
        }

        expect($fields['name'] ?? null)->toBe(basename(dirname($path)), 'The skill name is its folder name.')
            ->and(trim($fields['description'] ?? ''))->not->toBe('', 'The skill has a description.');
    }
});

// Boost renders the guideline through Blade, with the package's provider loaded: the code must come out as written.
test('the guideline renders through blade with its code intact', function () {
    $rendered = Blade::render((string) file_get_contents(BOOST_ROOT.'/guidelines/core.blade.php'));

    expect($rendered)->not->toContain('@verbatim')
        ->and($rendered)->not->toContain('@endverbatim')
        ->and(substr_count($rendered, '<code-snippet name='))->toBe(3)
        ->and($rendered)->toContain("\$request->validate(['avatar' => 'required|image|max:2048']);")
        ->and($rendered)->toContain("\$request->user()->update(['avatar' => \$upload->hash]);")
        ->and($rendered)->toContain('uploaded($request->user()->avatar)->url;')
        ->and($rendered)->toContain("Image::make()->resize(maxWidth: 1920)->convert('webp')->compress(80)->thumbnail()")
        ->and($rendered)->toContain('Video::make()->resize(maxWidth: 1280)->compress(crf: 23)->thumbnail(at: 3)')
        ->and($rendered)->toContain('use Pharaonic\\Laravel\\Uploader\\Events\\UploadProcessed;');
});
