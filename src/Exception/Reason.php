<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Exception;

enum Reason: string
{
    case Authentication = 'authentication';
    case AccessDenied = 'access_denied';
    case NotFound = 'not_found';
    case RateLimited = 'rate_limited';
    case Upstream = 'upstream';
    case Connection = 'connection';
    case Transport = 'transport';
    case InvalidResponse = 'invalid_response';
    case Graphql = 'graphql';
    case MutationRejected = 'mutation_rejected';
    case TokenStorage = 'token_storage';
    case TokenBusy = 'token_busy';
    case Redirect = 'redirect';
    case OrderProtected = 'order_protected';
    case InvalidArgument = 'invalid_argument';
    case Configuration = 'configuration';
}
