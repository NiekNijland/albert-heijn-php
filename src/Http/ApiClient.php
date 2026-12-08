<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

use NiekNijland\AlbertHeijn\Auth\Authentication;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\Json;
use stdClass;

final readonly class ApiClient
{
    public function __construct(
        private Authentication $authentication,
        private ApiTransport $transport,
        private string $profile = 'anonymous',
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<array-key, mixed>
     */
    public function get(string $path, array $parameters = [], bool $member = false): array
    {
        return $this->request('GET', $path, $parameters, $member, true);
    }

    /**
     * Runs a read-only GraphQL query. With $lookup (lookup by id) a response whose data is null, with or without
     * errors, means the entity does not exist and is reported as not_found.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function query(string $query, array $variables = [], bool $member = false, bool $lookup = false): array
    {
        return $this->graphql($query, $variables, $member, true, $lookup);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function mutation(string $query, array $variables): array
    {
        return $this->graphql($query, $variables, true, false, false);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function graphql(string $query, array $variables, bool $member, bool $safe, bool $lookup): array
    {
        $response = $this->request('POST', '/graphql', ['query' => $query, 'variables' => $variables === [] ? new stdClass : $variables], $member, $safe);

        if (isset($response['errors']) && $response['errors'] !== []) {
            $codes = $this->errorCodes($response, outcomeUnknown: ! $safe);
            $auth = array_intersect($codes, ['UNAUTHENTICATED', 'UNAUTHORIZED', 'FORBIDDEN']) !== [];

            if ($lookup && ! $auth && ($response['data'] ?? null) === null) {
                throw new AhException(Reason::NotFound, 'AH did not return the requested item.');
            }

            throw new AhException($auth ? Reason::Authentication : Reason::Graphql, $auth ? 'AH requires a valid account session.' : 'AH rejected the GraphQL operation; no partial data is returned.', outcomeUnknown: ! $safe);
        }

        if ($lookup && ($response['data'] ?? null) === null) {
            throw new AhException(Reason::NotFound, 'AH did not return the requested item.');
        }

        return Json::object($response['data'] ?? null, outcomeUnknown: ! $safe);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<array-key, mixed>
     */
    private function request(string $method, string $path, array $parameters, bool $member, bool $safe): array
    {
        try {
            $token = $this->authentication->token($this->profile, $member);
        } catch (AhException $exception) {
            // Nothing was sent to the API yet, so a failed token step never leaves an unknown cart outcome.
            throw new AhException($exception->reason, $exception->getMessage(), $exception->status, $exception->retryAfter);
        }

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $this->transport->send($method, $path, $parameters, $token->accessToken, $safe);
            } catch (AhException $exception) {
                if ($exception->status !== 401) {
                    throw $exception;
                }

                $this->authentication->invalidate($this->profile, $token->accessToken);

                if (! $safe || $attempt === 1) {
                    throw $exception;
                }

                $token = $this->authentication->token($this->profile, $member);

                continue;
            }

            if ($path === '/graphql' && array_intersect($this->errorCodes($response, outcomeUnknown: ! $safe), ['UNAUTHENTICATED', 'UNAUTHORIZED']) !== []) {
                $this->authentication->invalidate($this->profile, $token->accessToken);

                if ($safe && $attempt === 0) {
                    $token = $this->authentication->token($this->profile, $member);

                    continue;
                }
            }

            return $response;
        }
    }

    /**
     * @param  array<array-key, mixed>  $response
     * @return list<string>
     */
    private function errorCodes(array $response, bool $outcomeUnknown): array
    {
        $codes = [];

        foreach (Json::objects($response['errors'] ?? [], $outcomeUnknown) as $error) {
            $extensions = Json::object($error['extensions'] ?? [], $outcomeUnknown);
            $code = $extensions['code'] ?? 'UNKNOWN';

            if (! is_string($code)) {
                throw AhException::malformed($outcomeUnknown);
            }

            $codes[] = $code;
        }

        return $codes;
    }
}
