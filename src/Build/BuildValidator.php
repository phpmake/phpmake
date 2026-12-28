<?php

namespace PhpMake\Build;

use PhpMake\Task\TaskDefinitionRegistry;

/** Validates build configuration fields, targets, dependencies, and task parameters. */
final class BuildValidator
{
    /**
     * Returns validation errors found in a build configuration.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function validate(array $config): array
    {
        $errors = [];
        foreach (array_keys($config) as $key) {
            if (!in_array($key, ['name', 'description', 'version', 'targets', 'default_target'], true)) {
                $errors[] = sprintf("Unknown top-level property '%s'.", (string) $key);
            }
        }

        foreach (['name', 'description', 'version', 'targets', 'default_target'] as $field) {
            if (!array_key_exists($field, $config)) {
                $errors[] = sprintf('Missing required field: %s.', $field);
            }
        }

        foreach (['name', 'description', 'version'] as $field) {
            if (!isset($config[$field]) || !is_string($config[$field]) || trim($config[$field]) === '') {
                $errors[] = sprintf("Field '%s' must be a non-empty string.", $field);
            }
        }

        if (!is_array($config['targets'] ?? null)) {
            $errors[] = "Field 'targets' must be an object/array.";
            return $errors;
        }

        $targets = $config['targets'];
        $default = $config['default_target'] ?? null;
        if (!is_string($default) || trim($default) === '' || !array_key_exists($default, $targets)) {
            $errors[] = sprintf(
                "Default target '%s' does not exist or is invalid.",
                is_scalar($default) ? (string) $default : '[invalid]'
            );
        }

        foreach ($targets as $targetName => $target) {
            // json_decode(..., true) converts numeric object keys to integers.
            // The JSON schema permits these names, so validate their string form.
            $targetName = (string) $targetName;
            if (trim($targetName) === '') {
                $errors[] = 'Target names must be non-empty strings.';
            }

            if (!is_array($target)) {
                $errors[] = sprintf("Target '%s' must be an object.", $targetName);
                continue;
            }

            foreach (array_keys($target) as $key) {
                if (!in_array($key, ['description', 'depends', 'tasks'], true)) {
                    $errors[] = sprintf("Unknown property '%s' in target '%s'.", (string) $key, $targetName);
                }
            }

            if (array_key_exists('description', $target) && !is_string($target['description'])) {
                $errors[] = sprintf("Target '%s' description must be a string.", $targetName);
            }

            $depends = array_key_exists('depends', $target) ? $target['depends'] : [];
            if (!is_array($depends)) {
                $errors[] = sprintf("Target '%s' dependencies must be an array.", $targetName);
            } else {
                foreach ($depends as $dependency) {
                    if (!is_string($dependency) || !array_key_exists($dependency, $targets)) {
                        $errors[] = sprintf(
                            "Target '%s' depends on missing or invalid target '%s'.",
                            $targetName,
                            is_scalar($dependency) ? (string) $dependency : '[invalid]'
                        );
                    }
                }
            }

            if (!isset($target['tasks']) || !is_array($target['tasks'])) {
                $errors[] = sprintf("Target '%s' has no valid 'tasks' array.", $targetName);
                continue;
            }

            foreach ($target['tasks'] as $index => $task) {
                if (!is_array($task)) {
                    $errors[] = sprintf("Task %s in target '%s' must be an object.", (string) $index, $targetName);
                    continue;
                }

                foreach (array_keys($task) as $key) {
                    if (!in_array($key, ['type', 'params'], true)) {
                        $errors[] = sprintf("Unknown property '%s' in task %s of target '%s'.", (string) $key, (string) $index, $targetName);
                    }
                }

                $type = $task['type'] ?? null;
                if (!is_string($type) || $type === '') {
                    $errors[] = sprintf("Task %s in target '%s' has no valid 'type'.", (string) $index, $targetName);
                    continue;
                }

                if (!array_key_exists('params', $task) || !is_array($task['params'])) {
                    $errors[] = sprintf("Task %s in target '%s' has no valid 'params' object.", (string) $index, $targetName);
                    continue;
                }

                $params = $task['params'];

                $definition = TaskDefinitionRegistry::find($type);
                if ($definition === null) {
                    $errors[] = sprintf("Unknown task type '%s' in target '%s'.", $type, $targetName);
                    continue;
                }

                $required = $definition['required'];
                $allowedParams = $definition['allowed'];
                foreach (array_keys($params) as $key) {
                    if (!in_array($key, $allowedParams, true)) {
                        $errors[] = sprintf("Unknown parameter '%s' for %s task in target '%s'.", (string) $key, $type, $targetName);
                    }
                }

                foreach ($required as $key) {
                    $allowEmptyEcho = $type === 'echo' && $key === 'message';
                    if (!array_key_exists($key, $params) || !is_string($params[$key]) || (!$allowEmptyEcho && trim($params[$key]) === '')) {
                        $errors[] = sprintf("%s task in target '%s' requires non-empty string '%s'.", ucfirst($type), $targetName, $key);
                    }
                }

                if ($type === 'exec') {
                    if (array_key_exists('args', $params) && (!is_array($params['args']) || array_filter($params['args'], static fn($value): bool => !is_scalar($value)) !== [])) {
                        $errors[] = sprintf("Exec task in target '%s' has invalid 'args' (expected scalar array).", $targetName);
                    }

                    if (array_key_exists('timeout', $params) && (
                        (!is_int($params['timeout']) && !is_float($params['timeout']))
                        || !is_finite((float) $params['timeout'])
                        || (float) $params['timeout'] <= 0
                        || (float) $params['timeout'] > 86400
                    )) {
                        $errors[] = sprintf("Exec task in target '%s' has invalid 'timeout' (expected a number greater than 0 and at most 86400).", $targetName);
                    }
                }
            }
        }

        // Detect circular dependencies only after basic structure is valid.
        if ($errors === []) {
            $errors = array_merge($errors, $this->detectCircularDependencies($targets));
        }

        return $errors;
    }

    /**
     * Detects circular dependencies among targets.
     *
     * @param array<string|int, mixed> $targets
     * @return list<string>
     */
    private function detectCircularDependencies(array $targets): array
    {
        $errors = [];
        $visiting = [];
        $visited = [];

        foreach (array_keys($targets) as $start) {
            $start = (string) $start;
            if (isset($visited[$start])) {
                continue;
            }

            $path = [];
            if ($this->hasCycle($targets, $start, $visiting, $visited, $path)) {
                $cycle = implode(' -> ', $path);
                $errors[] = sprintf("Circular dependency detected: %s.", $cycle);
            }
        }

        return $errors;
    }

    /**
     * Depth-first cycle detection.
     *
     * @param array<string|int, mixed> $targets
     * @param array<string, true> $visiting
     * @param array<string, true> $visited
     * @param list<string> $path
     */
    private function hasCycle(
        array $targets,
        string $current,
        array &$visiting,
        array &$visited,
        array &$path
    ): bool {
        if (isset($visiting[$current])) {
            $path[] = $current;
            return true;
        }

        if (isset($visited[$current])) {
            return false;
        }

        $visiting[$current] = true;
        $path[] = $current;

        $target = $targets[$current] ?? null;
        $depends = is_array($target) && isset($target['depends']) && is_array($target['depends'])
            ? $target['depends']
            : [];

        foreach ($depends as $dependency) {
            if (!is_string($dependency) || !array_key_exists($dependency, $targets)) {
                continue;
            }

            if ($this->hasCycle($targets, $dependency, $visiting, $visited, $path)) {
                return true;
            }
        }

        array_pop($path);
        unset($visiting[$current]);
        $visited[$current] = true;

        return false;
    }
}
