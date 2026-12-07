<?php
/**
 * This file is part of the MagePsycho_OpenTelemetry package.
 *
 * @author    Raj KB <rajkb@magepsycho.com>
 * @copyright Copyright (c) 2025 MumzWorld (https://www.mumzworld.com) - original work
 * @copyright Copyright (c) 2025 MagePsycho (https://www.magepsycho.com) - modifications
 */
declare(strict_types=1);

namespace MagePsycho\OpenTelemetry\Instrumentation\Cli;

use Magento\Framework\Console\Cli;
use MagePsycho\OpenTelemetry\Instrumentation\AbstractInstrumentation;
use MagePsycho\OpenTelemetry\Instrumentation\Util\RequestStats;
use OpenTelemetry\Context\Context;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Throwable;

class CliInstrumentation extends AbstractInstrumentation
{
    public const INSTRUMENTATION_NAME = 'io.opentelemetry.contrib.php.magento.cli';
    private const SPAN_NAME_PREFIX = 'Cli:';

    private const SKIPPED_COMMANDS = ['cron:run'];

    /**
     * @inheritdoc
     * phpcs:disable Magento2.Functions.StaticFunction
     */
    protected static function getInstrumentationName(): string
    {
        return self::INSTRUMENTATION_NAME;
    }

    /**
     * @inheritdoc
     */
    public static function register(): void
    {
        self::instrumentCliRun();
        self::instrumentCommandRun();
    }

    /**
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    private static function instrumentCliRun(): void
    {
        self::hookOutermost(
            Cli::class,
            'doRun',
            static function (
                Cli     $subject,
                array   $params,
                string  $class,
                string  $function,
                ?string $filename,
                ?int    $lineno,
            ) {
                $spanName = sprintf('%s %s', self::SPAN_NAME_PREFIX, self::resolveCommandName($params[0] ?? null));
                $builder = self::createSpanBuilder(
                    $spanName,
                    $function,
                    $class,
                    $filename,
                    $lineno,
                );

                // The root span: started under the current (empty) context on purpose.
                self::startSpanAndAttachToContext($builder, Context::getCurrent());
            },
            static function (
                Cli        $subject,
                array      $params,
                mixed      $returnValue,
                ?Throwable $exception,
            ) {
                $span = self::getActiveSpan();
                if ($span) {
                    RequestStats::applyTo($span);
                }
                self::endSpan($exception);
            },
        );
    }

    /**
     * Names the root span from the console input before any command runs
     *
     * The Command::run hook renames the root span once a command starts, but some runs never get there:
     * --version is answered by the application itself, and an unknown command fails while it is looked up.
     * Naming the span from the input up front keeps those traces identifiable instead of all reading
     * "bootstrap".
     *
     * @param mixed $input
     * @return string
     */
    private static function resolveCommandName(mixed $input): string
    {
        if (!$input instanceof InputInterface) {
            return 'bootstrap';
        }

        $commandName = $input->getFirstArgument();
        if (is_string($commandName) && $commandName !== '') {
            return $commandName;
        }

        if ($input->hasParameterOption(['--version', '-V'], true)) {
            return '--version';
        }

        return 'bootstrap';
    }

    /**
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    private static function instrumentCommandRun(): void
    {
        self::hookOutermost(
            Command::class,
            'run',
            static function (
                Command $subject,
                array   $params,
                string  $class,
                string  $function,
                ?string $filename,
                ?int    $lineno,
            ) {
                $commandName = $subject->getName() ?: 'unknown';
                self::updateRootSpanName(sprintf('%s %s', self::SPAN_NAME_PREFIX, $commandName));
                if (in_array($commandName, self::SKIPPED_COMMANDS)) {
                    return;
                }

                $spanName = sprintf(
                    '%s:run',
                    self::extractClassName($class)
                );
                $builder = self::createSpanBuilder(
                    $spanName,
                    $function,
                    $class,
                    $filename,
                    $lineno,
                );

                self::startSpanAndAttachToContext($builder);
            },
            static function (
                Command    $subject,
                array      $params,
                mixed      $returnValue,
                ?Throwable $exception,
            ) {
                if (in_array($subject->getName(), self::SKIPPED_COMMANDS)) {
                    return;
                }
                self::endSpan($exception);
            },
        );
    }
    //phpcs:enable Magento2.Functions.StaticFunction
}
