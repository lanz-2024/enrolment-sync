<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\AppSecret;
use EnrolmentSync\Config;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Exception\AlreadyApplied;
use EnrolmentSync\Exception\CsvFormatError;
use EnrolmentSync\Exception\DatabaseError;
use EnrolmentSync\Exception\FileError;
use EnrolmentSync\Exception\ImportLocked;
use EnrolmentSync\Exception\InvalidToken;
use EnrolmentSync\Exception\PlanChanged;
use EnrolmentSync\Exception\SchemaMissing;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\ImportSource;
use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\PreviewToken;
use EnrolmentSync\Import\Reason;

/**
 * The HTTP front end: turns requests into calls to ImportService and the results into JSON.
 *
 * @phpstan-import-type Meta from PreviewStore
 */
final readonly class Api
{
    private const int MAX_LIMIT = 500;

    private const int DEFAULT_LIMIT = 100;

    /** A host name or bracketed IPv6 address with an optional port; no user name, path or query. */
    private const string AUTHORITY = '(\[[0-9a-f:.]+\]|[a-z0-9._-]+)(?::[0-9]+)?';

    private ImportService $imports;

    private PreviewStore $previews;

    public function __construct(private Config $config)
    {
        $this->imports = new ImportService($config);
        $this->previews = new PreviewStore($config->storageDir);
    }

    public function handle(Request $request): Response
    {
        try {
            $this->checkSource($request);

            return $this->route($request);
        } catch (HttpError $e) {
            return Response::error($e->status, $e->errorCode, $e->getMessage());
        } catch (CsvFormatError | FileError $e) {
            return Response::error(422, 'invalid_file', $e->getMessage());
        } catch (InvalidToken $e) {
            return Response::error(403, 'invalid_token', $e->getMessage());
        } catch (PlanChanged $e) {
            return Response::error(409, 'plan_changed', $e->getMessage());
        } catch (AlreadyApplied $e) {
            return Response::error(409, 'already_applied', $e->getMessage());
        } catch (ImportLocked $e) {
            return Response::error(423, 'import_locked', $e->getMessage());
        } catch (SchemaMissing $e) {
            return Response::error(503, 'schema_missing', $e->getMessage());
        } catch (DatabaseError $e) {
            // The details name the server and its tables; they belong in the log.
            error_log($e->getMessage());

            return Response::error(503, 'database_error', 'the database is not available or refused the operation');
        } catch (\Throwable $e) {
            error_log((string) $e);

            return Response::error(500, 'internal_error', 'something went wrong on the server; see its log');
        }
    }

    /**
     * Refuses what a foreign web page could make a browser send here: a name of its own that it has
     * pointed at this machine still shows in Host, and a cross-site POST names the page in Origin.
     */
    private function checkSource(Request $request): void
    {
        if (!$this->namesAllowedHost('', $request->host)) {
            throw new HttpError(403, 'forbidden_host', 'the server does not answer to this host name');
        }
        if (
            $request->method === 'POST'
            && $request->origin !== null
            && !$this->namesAllowedHost('[a-z][a-z0-9+.-]*://', $request->origin)
        ) {
            throw new HttpError(403, 'forbidden_origin', 'requests from this web page are not accepted');
        }
    }

    private function namesAllowedHost(string $scheme, string $value): bool
    {
        return preg_match('#^' . $scheme . self::AUTHORITY . '$#Di', $value, $match) === 1
            && in_array(strtolower($match[1]), $this->config->allowedHosts, true);
    }

    private function route(Request $request): Response
    {
        $pattern = '#^/api/(?:(health)|imports(?:/([^/]+)(?:/(rows|removals|rejects\.csv|apply))?)?)$#D';
        if (preg_match($pattern, $request->path, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new HttpError(404, 'not_found', 'there is nothing at this address');
        }
        $id = $match[2] ?? null;
        $part = $match[1] ?? $match[3] ?? null;

        $isPost = $part === 'apply' || ($part === null && $id === null);
        if ($request->method !== ($isPost ? 'POST' : 'GET')) {
            throw new HttpError(405, 'method_not_allowed', sprintf('use %s here', $isPost ? 'POST' : 'GET'));
        }

        if ($part === 'health') {
            return $this->health();
        }
        if ($id === null) {
            return $this->create($request);
        }

        $meta = preg_match('/^[a-f0-9]{16}$/D', $id) === 1 ? $this->previews->meta($id) : null;
        if ($meta === null) {
            throw new HttpError(404, 'not_found', 'there is no such import');
        }

        return match ($part) {
            'rows' => $this->rows($request, $id),
            'removals' => Response::json($this->previews->removals($id, ...self::paging($request))),
            'rejects.csv' => Response::csvDownload($this->previews->rejectsPath($id), 'rejects.csv'),
            'apply' => $this->apply($request, $meta),
            default => Response::json($this->describe($meta)),
        };
    }

    private function health(): Response
    {
        try {
            ConnectionFactory::connect($this->config);
            $database = true;
        } catch (DatabaseError $e) {
            error_log($e->getMessage());
            $database = false;
        }

        return Response::json(['status' => 'ok', 'database' => $database]);
    }

    private function create(Request $request): Response
    {
        $upload = $request->upload('file');
        $options = new ImportOptions($request->formFlag('keepMissing'));
        $tokens = new PreviewToken(AppSecret::load($this->config), $this->config->previewTokenTtlSeconds);
        $id = $this->previews->create($upload['path']);

        try {
            $meta = $this->imports->preview(
                $this->previews->uploadPath($id),
                $options,
                function (Plan $plan) use ($id, $upload, $options, $tokens): array {
                    $this->previews->writePlan($id, $plan);
                    $token = $tokens->issue($plan->fileSha256, $plan->digest, $options->keepMissing);

                    return [
                        'id' => $id,
                        'fileName' => $upload['name'],
                        'sha256' => $plan->fileSha256,
                        'createdAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DATE_ATOM),
                        'keepMissing' => $options->keepMissing,
                        'summary' => $plan->summary->toArray(),
                        'warnings' => $plan->warnings,
                        'token' => $token['token'],
                        'tokenExpiresAt' => $token['expiresAt']->format(\DATE_ATOM),
                        'digest' => $plan->digest,
                    ];
                },
            );
            $this->previews->writeMeta($id, $meta);
        } catch (\Throwable $e) {
            $this->previews->discard($id);
            if ($e instanceof FileError) {
                // The client knows the file by its own name, not by where the server put it.
                throw new FileError(str_replace($this->previews->uploadPath($id), $upload['name'], $e->getMessage()));
            }

            throw $e;
        }

        return Response::json(['applied' => null] + self::publicMeta($meta), 201);
    }

    private function rows(Request $request, string $id): Response
    {
        $action = $request->query('action');
        $reason = $request->query('reason');
        if ($action !== '' && Action::tryFrom($action) === null) {
            throw new HttpError(400, 'invalid_query', 'unknown action');
        }
        if ($reason !== '' && Reason::tryFrom($reason) === null) {
            throw new HttpError(400, 'invalid_query', 'unknown reason');
        }

        return Response::json(
            $this->previews->rows($id, $action, $reason, $request->query('q'), ...self::paging($request)),
        );
    }

    /**
     * @param Meta $meta
     */
    private function apply(Request $request, array $meta): Response
    {
        $token = $request->json()['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new HttpError(400, 'token_required', 'send the token of the preview as {"token": "..."}');
        }
        // Checked before the token: whoever retries an import that worked should learn that it worked.
        if ($this->imports->findAppliedPreview($meta['id']) !== null) {
            throw new AlreadyApplied('this import was already applied');
        }
        (new PreviewToken(AppSecret::load($this->config), $this->config->previewTokenTtlSeconds))
            ->verify($token, $meta['sha256'], $meta['digest'], $meta['keepMissing']);

        $run = $this->imports->apply(
            $this->previews->uploadPath($meta['id']),
            new ImportOptions($meta['keepMissing']),
            ImportSource::Api,
            fileName: $meta['fileName'],
            expectedDigest: $meta['digest'],
            previewId: $meta['id'],
        );

        return Response::json($run->toArray());
    }

    /**
     * Whether a preview was applied is looked up in the database, where it is committed with the
     * import itself. A copy in meta.json could be lost between the two.
     *
     * @param Meta $meta
     *
     * @return array<string, mixed>
     */
    private function describe(array $meta): array
    {
        return ['applied' => $this->imports->findAppliedPreview($meta['id'])?->toArray()] + self::publicMeta($meta);
    }

    /**
     * @param Meta $meta
     *
     * @return array<string, mixed>
     */
    private static function publicMeta(array $meta): array
    {
        return array_diff_key($meta, ['digest' => true]);
    }

    /**
     * @return array{offset: int, limit: int}
     */
    private static function paging(Request $request): array
    {
        $numbers = [];
        foreach (['offset' => 0, 'limit' => self::DEFAULT_LIMIT] as $name => $default) {
            $value = $request->query($name);
            $number = $value === '' ? $default : filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => $name === 'limit' ? 1 : 0],
            ]);
            if ($number === false) {
                throw new HttpError(400, 'invalid_query', sprintf('%s must be a whole number', $name));
            }
            $numbers[$name] = $number;
        }

        return ['offset' => $numbers['offset'], 'limit' => min($numbers['limit'], self::MAX_LIMIT)];
    }
}
