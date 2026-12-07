<?php
/**
 * This file is part of the MagePsycho_OpenTelemetry package.
 *
 * @author    Raj KB <rajkb@magepsycho.com>
 * @copyright Copyright (c) 2025 MumzWorld (https://www.mumzworld.com) - original work
 * @copyright Copyright (c) 2025 MagePsycho (https://www.magepsycho.com) - modifications
 */
declare(strict_types=1);

namespace MagePsycho\OpenTelemetry\Instrumentation\Util\Traits;

use MagePsycho\OpenTelemetry\Instrumentation\InstrumentationGuard;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SemConv\TraceAttributes;
use Throwable;

trait SpanBuilderTrait
{
    /**
     * Creates and configures a span builder with attributes for tracing.
     *
     * @param string      $spanName  The name of the span.
     * @param string      $function  The function name being traced.
     * @param string      $class     The class name where the function is located.
     * @param string|null $filename  The filename where the function is defined.
     * @param int|null    $lineno    The line number where the function is defined.
     *
     * @return SpanBuilderInterface
     * phpcs:disable Magento2.Functions.StaticFunction
     */
    protected static function createSpanBuilder(
        string $spanName,
        string $function,
        string $class,
        ?string $filename,
        ?int $lineno,
    ): SpanBuilderInterface {
        /** @psalm-suppress ArgumentTypeCoercion */
        return (new CachedInstrumentation(static::getInstrumentationName()))
            ->tracer()
            ->spanBuilder($spanName)
            ->setAttribute(TraceAttributes::CODE_FUNCTION_NAME, $function)
            // The generated Interceptor is plumbing; report the class it wraps.
            ->setAttribute(TraceAttributes::CODE_NAMESPACE, preg_replace('/\\\\Interceptor$/', '', $class))
            ->setAttribute(TraceAttributes::CODE_FILEPATH, $filename)
            ->setAttribute(TraceAttributes::CODE_LINE_NUMBER, $lineno);
    }

    /**
     * Start a span with the given builder and attach it to the current context
     *
     * @param SpanBuilderInterface $builder The span builder
     * @param ContextInterface|null $parent Explicit parent, e.g. a context extracted from inbound
     *                                      trace headers. Defaults to the current context.
     * @return SpanInterface The created span
     */
    protected static function startSpanAndAttachToContext(
        SpanBuilderInterface $builder,
        ?ContextInterface $parent = null
    ): SpanInterface {
        if ($parent === null) {
            $parent = Context::getCurrent();
            if (!self::canStartChildSpan($parent)) {
                /*
                 * No root span yet (bootstrap before Cli::doRun() / Bootstrap::run(), or shutdown after it):
                 * a span here would export as a trace of its own. Attach a non-recording span instead, so
                 * the post hook's endSpan() still detaches the scope it expects and ends a no-op span.
                 */
                $span = Span::getInvalid();
                Context::storage()->attach($span->storeInContext($parent));

                return $span;
            }
        }
        $span = $builder->setParent($parent)->startSpan();
        Context::storage()->attach($span->storeInContext($parent));

        return $span;
    }

    /**
     * Whether a span started under this context would have a parent.
     *
     * Spans started with an explicit parent (a root span, a unit of work) are not checked: only those that
     * take the current context. Set OTEL_MAGENTO_ORPHAN_SPANS=true to keep parentless spans, e.g. to see
     * what Magento does while it boots.
     *
     * @param ContextInterface $context
     * @return bool
     */
    protected static function canStartChildSpan(ContextInterface $context): bool
    {
        static $keepOrphans = null;
        $keepOrphans ??= InstrumentationGuard::isFlagEnabled(InstrumentationGuard::ORPHAN_SPANS_FLAG);

        return $keepOrphans || Span::fromContext($context)->getContext()->isValid();
    }

    /**
     * Ends a span and records an exception if provided.
     *
     * @param Throwable|null $exception      Exception to be recorded (if any).
     * @param array          $spanAttributes Additional attributes to set on the span.
     *
     * @return void
     */
    protected static function endSpan(?Throwable $exception, array $spanAttributes = []): void
    {
        $scope = Context::storage()->scope();
        if (!$scope) {
            return;
        }
        $scope->detach();
        $span = Span::fromContext($scope->context());

        foreach ($spanAttributes as $attribute => $value) {
            $span->setAttribute($attribute, $value);
        }

        if ($exception) {
            $span->recordException($exception, [TraceAttributes::EXCEPTION_MESSAGE => $exception->getMessage()]);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        }

        $span->end();
    }

    /**
     * Returns the current active span from context.
     *
     * @return SpanInterface|null
     */
    protected static function getActiveSpan(): ?SpanInterface
    {
        $scope = Context::storage()->scope();
        return $scope ? Span::fromContext($scope->context()) : null;
    }

    //phpcs:enable Magento2.Functions.StaticFunction
}
