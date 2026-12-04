<?php

namespace App\Domain\Remote;

use InvalidArgumentException;

/**
 * Platform-side mirror of the operations registered in mwt-agent. Both sides
 * validate: the platform never sends what the agent would reject.
 */
class RemoteCommandRegistry
{
    /** @var array<string, array{parameters: array<string, string>, cancellable: bool}> */
    private const COMMANDS = [
        'diagnostic.sleep' => ['parameters' => ['seconds' => '/^[1-9][0-9]{0,4}$/D'], 'cancellable' => true],
        'diagnostic.fail' => ['parameters' => ['code' => '/^[1-9][0-9]?$/D'], 'cancellable' => false],
        'diagnostic.lines' => ['parameters' => ['count' => '/^[1-9][0-9]{0,3}$/D'], 'cancellable' => true],
        'collector.742' => ['parameters' => [
            'distribution' => '/^[0-9a-f]{64}$/D',
            'source' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'package' => '/^[a-z][a-z0-9_-]{0,63}$/D',
            'workers' => '/^(auto|[1-4])$/D',
        ], 'cancellable' => true],
        'consolidator.prepare' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
            'reset' => '/^[01]$/D',
        ], 'cancellable' => true],
        'consolidator.upgrade' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
            'target' => '/^[0-9a-f]{64}$/D',
        ], 'cancellable' => false],
        'consolidator.run' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
            'workers' => '/^(auto|[1-4])$/D',
        ], 'cancellable' => true],
        'consolidator.plugins-approve' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
        ], 'cancellable' => false],
        'consolidator.identity-apply' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
        ], 'cancellable' => false],
        'consolidator.identity-reconcile' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
        ], 'cancellable' => false],
        'consolidator.plugin-inspect' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
            'component' => '/^[a-z][a-z0-9]*_[a-z][a-z0-9_]{0,60}$/D',
            'repository' => '/^[A-Za-z0-9_-]{8,140}$/D',
            'commit' => '/^[0-9a-f]{40}$/D',
        ], 'cancellable' => true],
        'consolidator.plugin-promote' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
            'components' => '/^[a-z][a-z0-9]*_[a-z][a-z0-9_]{0,60}(,[a-z][a-z0-9]*_[a-z][a-z0-9_]{0,60}){0,9}$/D',
            'approver' => '/^[A-Za-z0-9_-]{4,140}$/D',
        ], 'cancellable' => false],
        'consolidator.plugins-none' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'distribution' => '/^[0-9a-f]{64}$/D',
        ], 'cancellable' => false],
        'consolidator.site-upload' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'project' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',
            'execution' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',
            'sha' => '/^[0-9a-f]{64}$/D',
            'bucket' => '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D',
            'region' => '/^[a-z]{2}(-gov)?-[a-z]+-[1-9]$/D',
        ], 'cancellable' => true],
        'package.fetch' => ['parameters' => [
            'destination' => '/^[a-z0-9][a-z0-9-]{1,62}$/D',
            'project' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',
            'source' => '/^[a-z0-9][a-z0-9_-]{0,63}$/D',
            'sha' => '/^[0-9a-f]{64}$/D',
            'bucket' => '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D',
            'region' => '/^[a-z]{2}(-gov)?-[a-z]+-[1-9]$/D',
        ], 'cancellable' => true],
        'package.upload' => ['parameters' => [
            'collector' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',
            'project' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',
            'bucket' => '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D',
            'region' => '/^[a-z]{2}(-gov)?-[a-z]+-[1-9]$/D',
        ], 'cancellable' => true],
    ];

    /**
     * @param  array<string, string>  $parameters
     * @return array{key: string, arguments: list<string>, parameters: array<string, string>, cancellable: bool}
     */
    public function resolve(string $key, array $parameters): array
    {
        $definition = self::COMMANDS[$key] ?? null;
        if ($definition === null) {
            throw new InvalidArgumentException('La operación remota no está registrada.');
        }
        // The optional recovery reference is an operation identifier, never a path.
        if ($key === 'collector.742' && array_key_exists('resume', $parameters)) {
            $definition['parameters']['resume'] = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
        }
        if (array_diff_key($parameters, $definition['parameters']) !== [] || array_diff_key($definition['parameters'], $parameters) !== []) {
            throw new InvalidArgumentException('Los parámetros no coinciden con la operación registrada.');
        }
        ksort($parameters, SORT_STRING);
        $arguments = [];
        foreach ($parameters as $name => $value) {
            if (preg_match($definition['parameters'][$name], $value) !== 1) {
                throw new InvalidArgumentException('Un parámetro de la operación remota no es válido.');
            }
            $arguments[] = $name.'='.$value;
        }
        if ($key === 'diagnostic.sleep' && (int) $parameters['seconds'] > 86400) {
            throw new InvalidArgumentException('La espera de diagnóstico no puede superar un día.');
        }

        return ['key' => $key, 'arguments' => $arguments, 'parameters' => $parameters, 'cancellable' => $definition['cancellable']];
    }
}
