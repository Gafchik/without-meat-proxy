<?php

namespace App\Nomeat;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Makes sending safe to repeat. When a connection breaks, the sender cannot know whether the message was
 * saved, so the same call within a few minutes returns the first result instead of sending again.
 */
class Repeats
{
    /**
     * @param  array<string, mixed>  $call  what makes two calls the same, the sending session included
     * @param  Closure(): array<string, mixed>  $send
     * @return array<string, mixed>
     */
    public function once(array $call, Closure $send): array
    {
        $call = array_filter($call, fn ($value) => $value !== null);
        ksort($call);
        $key = 'nomeat:sent:'.hash('sha256', json_encode($call, JSON_THROW_ON_ERROR));

        // The repeat may arrive while the first call is still being saved
        return Cache::lock("{$key}:lock", 30)->block(10, function () use ($key, $send) {
            // Still waits for the button: that is what the answer has to say
            if (isset(($first = Cache::get($key))['request_id'])) {
                return $first;
            }

            if ($first) {
                // Who is online may have changed since
                unset($first['status']);

                return ['already_sent' => 'The same call went through a moment ago, this is its result. Nothing was sent twice. If you do mean to say it once more, word it differently.', ...$first];
            }

            // A refused call throws and is not remembered, so it can be tried again
            $result = $send();
            Cache::put($key, $result, config('nomeat.repeat_window'));

            return $result;
        });
    }
}
