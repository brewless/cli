<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The brewless.yml of a project: which organisation and application it is.
 * It holds no secrets and belongs in the repository.
 */
final class Project
{
    public const string FILE = 'brewless.yml';

    /**
     * What an organisation's name may be: it becomes the first label of the
     * host the client sends its token to, so anything else (`evil.example#`,
     * `a@evil.example/`) could send that token to another host.
     */
    public const string ORGANISATION = '/^[a-z0-9-]+$/D';

    public function __construct(
        public readonly string $organisation,
        public readonly string $application,
        public readonly string $framework,
        /** The PHP version releases are built for, such as "8.4"; null leaves the choice to Brewless. */
        public readonly ?string $php = null,
    ) {}

    public static function isOrganisation(string $organisation): bool
    {
        return preg_match(self::ORGANISATION, $organisation) === 1;
    }

    public static function exists(string $directory): bool
    {
        return is_file($directory.'/'.self::FILE);
    }

    public static function read(string $directory): self
    {
        if (! self::exists($directory)) {
            throw new RuntimeException('There is no '.self::FILE.' here. Run: brewless init');
        }

        try {
            $data = Yaml::parseFile($directory.'/'.self::FILE);
        } catch (ParseException $exception) {
            throw new RuntimeException(self::FILE.' cannot be read on line '.$exception->getParsedLine().': '.$exception->getMessage());
        }

        foreach (['organisation', 'application'] as $key) {
            if (! is_array($data) || ! is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new RuntimeException(self::FILE.' has no "'.$key.'". Run brewless init again, or add it by hand.');
            }
        }

        // A host name is the same in any case, and `brewless login` keeps a sign-in under the lowercase name.
        $data['organisation'] = strtolower($data['organisation']);

        if (! self::isOrganisation($data['organisation'])) {
            throw new RuntimeException(self::FILE.': "'.$data['organisation'].'" cannot be an organisation: lowercase letters, digits and dashes, as in <organisation>.'.config('brewless.host').'.');
        }

        // YAML reads an unquoted 8.4 as a number; that is taken as it is meant.
        $php = $data['php'] ?? null;
        $php = is_float($php) || is_int($php) ? (string) $php : $php;

        if ($php !== null && (! is_string($php) || preg_match('/^\d+\.\d+$/', $php) !== 1)) {
            throw new RuntimeException(self::FILE.' names its PHP version in a way that cannot be read. Write it like: php: "8.4"');
        }

        return new self($data['organisation'], $data['application'], is_string($data['framework'] ?? null) ? $data['framework'] : 'generic', $php);
    }

    /**
     * Write the file. What it says besides which application this is, such
     * as the environments that `brewless init --from-vapor` carried over,
     * follows the four keys; each list or map after an empty line.
     *
     * @param  array<string, mixed>  $settings
     */
    public function write(string $directory, array $settings = []): void
    {
        $top = array_filter(['organisation' => $this->organisation, 'application' => $this->application, 'framework' => $this->framework, 'php' => $this->php], static fn (?string $value): bool => $value !== null);
        $parts = [];

        foreach ($settings as $key => $value) {
            if (is_array($value)) {
                $parts[] = Yaml::dump([$key => $value], 10, 2);
            } else {
                $top[$key] = $value;
            }
        }

        array_unshift($parts, Yaml::dump($top));

        file_put_contents($directory.'/'.self::FILE, "# Which application this is at Brewless. No secrets belong in this file.\n".implode("\n", $parts));
    }
}
