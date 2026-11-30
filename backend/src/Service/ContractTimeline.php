<?php

declare(strict_types=1);

namespace App\Service;

final class ContractTimeline
{
    /** Add changes of the same space's area to the signed contract's version intervals. */
    public static function withArea(array $contracts, array $spaces): array
    {
        $timeline = [];
        $index = 0;
        $square = $spaces[0]['square'];

        foreach ($contracts as $contract) {
            $start = $contract['valid_from'];
            $end = $contract['valid_to'];
            while (isset($spaces[$index]) && ($spaces[$index]['valid_from'] ?? '') <= ($start ?? '')) {
                $square = $spaces[$index++]['square'];
            }
            while (isset($spaces[$index]) && (null === $end || $spaces[$index]['valid_from'] < $end)) {
                $next = $spaces[$index++];
                if (0 === bccomp($square, $next['square'], max(strlen($square), strlen($next['square'])))) {
                    continue;
                }
                $timeline[] = array_replace($contract, ['square' => $square, 'valid_from' => $start, 'valid_to' => $next['valid_from']]);
                $start = $next['valid_from'];
                $square = $next['square'];
            }
            $timeline[] = array_replace($contract, ['square' => $square, 'valid_from' => $start]);
        }

        return $timeline;
    }
}
