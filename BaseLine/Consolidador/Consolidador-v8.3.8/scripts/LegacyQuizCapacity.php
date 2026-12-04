<?php
declare(strict_types=1);

/** Prove every transported attempt has a distinct compatible legacy inventory row. */
function p6_legacy_quiz_capacity_covers(array $sources, array $required): bool {
    $capacity = []; $adjacent = [];
    $edge = static function(string $from, string $to, int $amount) use (&$capacity, &$adjacent): void {
        $capacity[$from][$to] = ($capacity[$from][$to] ?? 0) + $amount;
        $capacity[$to][$from] ??= 0;
        $adjacent[$from][$to] = true; $adjacent[$to][$from] = true;
    };
    $total = array_sum($required);
    foreach ($required as $module => $amount) {
        if ($amount < 0) { throw new RuntimeException('QUIZ_ATTEMPT_CAPACITY_INVALID'); }
        $edge('start', 'module:'.$module, $amount);
    }
    foreach ($sources as $index => $source) {
        if ($source['count'] < 0) { throw new RuntimeException('QUIZ_ATTEMPT_CAPACITY_INVALID'); }
        $node = 'source:'.$index;
        $edge($node, 'end', $source['count']);
        foreach ($source['modules'] as $module) {
            if (isset($required[$module])) { $edge('module:'.$module, $node, $total); }
        }
    }
    $flow = 0;
    while ($flow < $total) {
        $previous = ['start' => null]; $queue = ['start'];
        for ($index = 0; $index < count($queue) && !array_key_exists('end', $previous); $index++) {
            $node = $queue[$index];
            foreach ($adjacent[$node] ?? [] as $next => $_) {
                if (!array_key_exists($next, $previous) && ($capacity[$node][$next] ?? 0) > 0) {
                    $previous[$next] = $node; $queue[] = $next;
                }
            }
        }
        if (!array_key_exists('end', $previous)) { return false; }
        $amount = $total - $flow;
        for ($node = 'end'; $node !== 'start'; $node = $previous[$node]) {
            $amount = min($amount, $capacity[$previous[$node]][$node]);
        }
        for ($node = 'end'; $node !== 'start'; $node = $previous[$node]) {
            $capacity[$previous[$node]][$node] -= $amount;
            $capacity[$node][$previous[$node]] += $amount;
        }
        $flow += $amount;
    }
    return true;
}
