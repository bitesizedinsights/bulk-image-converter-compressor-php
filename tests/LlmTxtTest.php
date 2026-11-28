<?php

declare(strict_types=1);

/**
 * Runs scripts/llm.php of a package root.
 *
 * @return array{int, string} exit code and output
 */
function runLlmScript(string $root, string ...$arguments): array
{
    $command = array_map(escapeshellarg(...), [PHP_BINARY, $root.'/scripts/llm.php', ...$arguments]);
    exec(implode(' ', $command).' 2>&1', $output, $code);

    return [$code, implode("\n", $output)];
}

function removeLlmDirectory(string $directory): void
{
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }

    rmdir($directory);
}

beforeEach(function (): void {
    $this->root = dirname(__DIR__);
    $this->temp = sys_get_temp_dir().'/llm-test-'.bin2hex(random_bytes(6));
    mkdir($this->temp);

    foreach (glob($this->root.'/llm*.txt') ?: [] as $file) {
        copy($file, $this->temp.'/'.basename($file));
    }

    $this->original = (string) file_get_contents($this->temp.'/llm.txt');
});

afterEach(function (): void {
    removeLlmDirectory($this->temp);
});

it('has up to date generated blocks', function (): void {
    [$code, $output] = runLlmScript($this->root, '--check');

    expect($code)->toBe(0, $output);
});

it('detects drift without writing, repairs it and keeps hand-written text', function (): void {
    $edited = str_replace('<!-- llm:end api -->', "- stale line\n<!-- llm:end api -->", $this->original);
    $edited .= "\nHand-written note.\n";
    file_put_contents($this->temp.'/llm.txt', $edited);

    [$code, $output] = runLlmScript($this->root, '--check', '--dir='.$this->temp);

    expect($code)->toBe(1)
        ->and($output)->toContain("block 'api' is out of date")->toContain('- - stale line')
        ->and(file_get_contents($this->temp.'/llm.txt'))->toBe($edited);

    [$code] = runLlmScript($this->root, '--dir='.$this->temp);

    expect($code)->toBe(0)
        ->and(file_get_contents($this->temp.'/llm.txt'))->toBe($this->original."\nHand-written note.\n");
});

it('fails on broken or missing markers and leaves the file alone', function (string $search, string $replace): void {
    $broken = str_replace($search, $replace, $this->original);
    file_put_contents($this->temp.'/llm.txt', $broken);

    foreach ([['--check'], []] as $arguments) {
        [$code, $output] = runLlmScript($this->root, ...[...$arguments, '--dir='.$this->temp]);

        expect($code)->toBe(2)->and($output)->toContain('llm.txt')
            ->and(file_get_contents($this->temp.'/llm.txt'))->toBe($broken);
    }
})->with([
    'missing end' => ["<!-- llm:end dto -->\n", ''],
    'missing block' => ["<!-- llm:generated dto -->\n", ''],
    'no markers at all' => ['<!-- llm:', '<!-- '],
    'malformed' => ['<!-- llm:generated enums -->', '<!-- llm:generate enums -->'],
    'duplicate' => ['<!-- llm:end facts -->', "<!-- llm:end facts -->\n<!-- llm:generated facts -->\n"
        .'<!-- llm:end facts -->'],
]);

it('detects a changed public default in the code', function (): void {
    $package = $this->temp.'/package';
    mkdir($package.'/vendor', 0777, true);
    $sources = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->root.'/src', FilesystemIterator::SKIP_DOTS),
    );

    foreach ($sources as $file) {
        $target = $package.'/src/'.substr($file->getPathname(), strlen($this->root.'/src/'));
        is_dir(dirname($target)) || mkdir(dirname($target), 0777, true);
        copy($file->getPathname(), $target);
    }

    mkdir($package.'/scripts');

    foreach (glob($this->root.'/scripts/llm*.php') ?: [] as $file) {
        copy($file, $package.'/scripts/'.basename($file));
    }

    copy($this->root.'/composer.json', $package.'/composer.json');
    $composer = json_decode((string) file_get_contents($package.'/composer.json'), true);
    $prefix = array_search('src/', $composer['autoload']['psr-4'], true);
    // The copied classes must win over the installed autoloader, which points at the real src/.
    file_put_contents($package.'/vendor/autoload.php', '<?php require '.var_export($this->root, true)
        .".'/vendor/autoload.php'; spl_autoload_register(function (string \$class): void {"
        .' $prefix = '.var_export($prefix, true).';'
        .' if (str_starts_with($class, $prefix)) {'
        ." \$file = __DIR__.'/../src/'.str_replace('\\\\', '/', substr(\$class, strlen(\$prefix))).'.php';"
        .' if (is_file($file)) { require $file; } } }, true, true);');

    [$code, $output] = runLlmScript($package, '--check', '--dir='.$this->temp);
    expect($code)->toBe(0, $output);

    $config = (string) file_get_contents($package.'/src/Config.php');
    file_put_contents($package.'/src/Config.php', str_replace('$requestTimeout = 90', '$requestTimeout = 91', $config));

    [$code, $output] = runLlmScript($package, '--check', '--dir='.$this->temp);
    expect($code)->toBe(1)->and($output)->toContain("block 'config' is out of date")->toContain('$requestTimeout = 91');
});

it('is linked from the README, names every client method and stays small', function (): void {
    $namespace = (string) array_search(
        'src/',
        json_decode((string) file_get_contents($this->root.'/composer.json'), true)['autoload']['psr-4'],
        true,
    );

    expect(file_get_contents($this->root.'/README.md'))->toContain('/llm.txt')
        ->and(strlen($this->original))->toBeLessThan(120_000);

    foreach ((new ReflectionClass($namespace.'Client'))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        expect($this->original)->toContain($method->getName().'(');
    }
});
