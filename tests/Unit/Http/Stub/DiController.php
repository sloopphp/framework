<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Http\Stub;

use Sloop\Http\Request\Request;

/**
 * Stub controller exercising every method-level DI path supported by RouteRequestHandler.
 */
final class DiController
{
    public static ?Request $lastRequest = null;

    public static mixed $lastId = null;

    public static mixed $lastPrice = null;

    public static mixed $lastFlag = null;

    public static mixed $lastName = null;

    public static mixed $lastPage = null;

    public static ?DiService $lastService = null;

    public static ?int $lastArgumentCount = null;

    public static function reset(): void
    {
        self::$lastArgumentCount = null;
        self::$lastRequest       = null;
        self::$lastId            = null;
        self::$lastPrice         = null;
        self::$lastFlag          = null;
        self::$lastName          = null;
        self::$lastPage          = null;
        self::$lastService       = null;
    }

    /**
     * @param mixed $id
     *
     * @noinspection PhpMissingParamTypeInspection, PhpUnused
     */
    public function untypedOnly($id): string
    {
        self::$lastId = $id;
        return 'untypedOnly';
    }

    /**
     * @param mixed $request
     * @param mixed $id
     *
     * @noinspection PhpMissingParamTypeInspection, PhpUnused
     */
    public function untypedRequestAndId($request, $id): string
    {
        self::$lastName = $request;
        self::$lastId   = $id;
        return 'untypedRequestAndId';
    }

    /**
     * @param mixed ...$ids
     *
     * @noinspection PhpMissingParamTypeInspection, PhpUnused
     */
    public function untypedVariadic(...$ids): string
    {
        self::$lastId = $ids;
        return 'untypedVariadic';
    }

    /** @noinspection PhpUnused */
    public function intVariadic(int ...$ids): string
    {
        self::$lastId = $ids;
        return 'intVariadic';
    }

    /** @noinspection PhpUnused */
    public function unionVariadic(int|string ...$ids): string
    {
        self::$lastId = $ids;
        return 'unionVariadic';
    }

    /** @noinspection PhpUnused */
    public function serviceVariadic(DiService ...$services): string
    {
        self::$lastId = $services;
        return 'serviceVariadic';
    }

    /** @noinspection PhpUnused */
    public function noParameters(): string
    {
        self::$lastArgumentCount = \func_num_args();
        return 'noParameters';
    }

    /** @noinspection PhpUnused */
    public function requestOnly(Request $request): string
    {
        self::$lastRequest = $request;
        return 'requestOnly';
    }

    /** @noinspection PhpUnused */
    public function requestAndInt(Request $request, int $id): string
    {
        self::$lastRequest = $request;
        self::$lastId      = $id;
        return 'requestAndInt';
    }

    /** @noinspection PhpUnused */
    public function requestAndFloat(Request $request, float $price): string
    {
        self::$lastRequest = $request;
        self::$lastPrice   = $price;
        return 'requestAndFloat';
    }

    /** @noinspection PhpUnused */
    public function requestAndBool(Request $request, bool $flag): string
    {
        self::$lastRequest = $request;
        self::$lastFlag    = $flag;
        return 'requestAndBool';
    }

    /** @noinspection PhpUnused */
    public function requestAndString(Request $request, string $name): string
    {
        self::$lastRequest = $request;
        self::$lastName    = $name;
        return 'requestAndString';
    }

    /** @noinspection PhpUnused */
    public function requestAndContainer(Request $request, DiService $service): string
    {
        self::$lastRequest = $request;
        self::$lastService = $service;
        return 'requestAndContainer';
    }

    /** @noinspection PhpUnused */
    public function builtinWithDefault(Request $request, int $page = 7): string
    {
        self::$lastRequest = $request;
        self::$lastPage    = $page;
        return 'builtinWithDefault';
    }

    /** @noinspection PhpUnused */
    public function unionTyped(Request $request, int|string $id): string
    {
        self::$lastRequest = $request;
        self::$lastId      = $id;
        return 'unionTyped';
    }

    /** @noinspection PhpUnused */
    public function nullableInt(Request $request, ?int $id): string
    {
        self::$lastRequest = $request;
        self::$lastId      = $id;
        return 'nullableInt';
    }

    /**
     * @param array<mixed> $id
     *
     * @noinspection PhpUnused
     */
    public function arrayTyped(Request $request, array $id): string
    {
        self::$lastId = $id;
        return 'arrayTyped';
    }

    /**
     * @param array<mixed> $id
     *
     * @noinspection PhpUnused
     */
    public function arrayWithDefault(Request $request, array $id = []): string
    {
        self::$lastId = $id;
        return 'arrayWithDefault';
    }

    /**
     * @param array<mixed>|null $id
     *
     * @noinspection PhpUnused
     */
    public function nullableArray(Request $request, ?array $id): string
    {
        self::$lastId = $id;
        return 'nullableArray';
    }

    /** @noinspection PhpUnused */
    public function callableTyped(Request $request, callable $id): string
    {
        self::$lastId = $id;
        return 'callableTyped';
    }

    /** @noinspection PhpUnused */
    public function mixedTyped(Request $request, mixed $id): string
    {
        self::$lastId = $id;
        return 'mixedTyped';
    }

    /**
     * @param mixed $id
     *
     * @noinspection PhpMissingParamTypeInspection, PhpUnused
     */
    public function untypedWithTyped(Request $request, $id): string
    {
        self::$lastId = $id;
        return 'untypedWithTyped';
    }

    /**
     * @param mixed $id
     *
     * @noinspection PhpMissingParamTypeInspection, PhpUnused
     */
    public function untypedWithDefault(Request $request, $id = 'none'): string
    {
        self::$lastId = $id;
        return 'untypedWithDefault';
    }

    /** @noinspection PhpUnused */
    public function unionWithDefault(Request $request, int|string $id = 1): string
    {
        self::$lastId = $id;
        return 'unionWithDefault';
    }

    /** @noinspection PhpUnused */
    public function nullableUnion(Request $request, int|string|null $id): string
    {
        self::$lastId = $id;
        return 'nullableUnion';
    }

    /** @noinspection PhpUnused */
    public function serviceNamedLikeARouteParameter(Request $request, DiService $id): string
    {
        self::$lastService = $id;
        return 'serviceNamedLikeARouteParameter';
    }

    /** @noinspection PhpUnused */
    public function nullableServiceNamedLikeARouteParameter(?DiService $id): string
    {
        self::$lastService = $id;
        return 'nullableServiceNamedLikeARouteParameter';
    }

    /** @noinspection PhpUnused */
    public function defaultedServiceNamedLikeARouteParameter(?DiService $id = null): string
    {
        self::$lastService = $id;
        return 'defaultedServiceNamedLikeARouteParameter';
    }

    /** @noinspection PhpUnused */
    public function enumNamedLikeARouteParameter(DiStatus $id): string
    {
        self::$lastId = $id;
        return 'enumNamedLikeARouteParameter';
    }

    /** @noinspection PhpUnused */
    public function contractNamedLikeARouteParameter(DiContract $id): string
    {
        self::$lastId = $id;
        return 'contractNamedLikeARouteParameter';
    }

    /** @noinspection PhpUnused */
    public function serviceWithAnotherCase(DiService $ID): string
    {
        self::$lastService = $ID;
        return 'serviceWithAnotherCase';
    }
}
