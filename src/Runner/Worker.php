<?php

declare(strict_types=1);

namespace App\Runner;

use App\Git\GitException;
use App\GitHub\GitHubException;
use App\Go\SavedOrders;
use App\Setup\Setup;
use App\Storage\GoStore;
use App\T3\T3Exception;
use Symfony\Component\Clock\ClockInterface;

/**
 * Works on every project where you pressed Go, one at a time.
 */
final readonly class Worker
{
    /** GitHub and T3 can be away for some minutes. After that it is up to you. */
    private const int MAX_ERRORS = 10;
    private const int WAIT = 30;

    public function __construct(private QueueRunner $queue, private GoStore $store, private Setup $setup, private ClockInterface $clock)
    {
    }

    /**
     * Works until the project stops. Returns false if there is none to work on.
     *
     * @param callable(Ticket): void $onChange
     * @param callable(string): void $onError
     */
    public function work(callable $onChange, callable $onError): bool
    {
        $project = $this->store->next();
        if (null === $project) {
            return false;
        }
        $errors = 0;
        $changed = static function (Ticket $ticket) use ($onChange, &$errors): void {
            $errors = 0;
            $onChange($ticket);
        };
        while (true) {
            $seen = $this->store->get($project)->change;
            try {
                // Better to hear about a missing model now than in the middle of a ticket.
                $problems = $this->setup->check($project) ?: $this->queue->run($project, $changed, new SavedOrders($this->store, $project))->problems;
                break;
            } catch (LostContact|GitHubException|GitException|T3Exception $e) {
                $problems = [$e->getMessage()];
                $onError($e->getMessage());
                if (++$errors >= self::MAX_ERRORS || !$this->store->get($project)->going) {
                    break;
                }
                $this->clock->sleep(self::WAIT);
            } catch (CannotContinue $e) {
                $problems = [$e->getMessage()];
                $onError($e->getMessage());
                break;
            } catch (\Throwable $e) {
                // A mistake in this app. Without this the runner would start again and hit it again, for ever.
                $problems = ['Ticket Runner failed: '.$e->getMessage()];
                $onError((string) $e);
                break;
            }
        }
        $this->store->stopped($project, $seen, $problems);

        return true;
    }
}
