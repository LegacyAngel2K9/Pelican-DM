<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Entities\JobException;
use App\Entities\JobNotFoundException;
use App\HTTP\ServerSentEventEncoder;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

final class JobsController extends BaseController
{
    public function index(): string
    {
        $viewer = $this->viewer();

        return view('jobs/index', [
            'user' => $viewer,
            'jobs' => Services::jobQueueService()->listVisibleTo((int) $viewer['id'], $this->isAdministrator($viewer)),
        ]);
    }

    public function show(string $id): string
    {
        $id     = (int) $id;
        $viewer = $this->viewer();

        try {
            $job = Services::jobQueueService()->findVisibleTo($id, (int) $viewer['id'], $this->isAdministrator($viewer));
        } catch (JobNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('jobs/show', [
            'user'  => $viewer,
            'job'   => $job,
            'steps' => Services::jobStepService()->list($id),
            'logs'  => Services::jobLogService()->tail($id),
        ]);
    }

    public function events(string $id): ResponseInterface
    {
        $id     = (int) $id;
        $viewer = $this->viewer();
        $after  = max($this->cursor($this->request->getGet('after')), $this->cursor($this->request->getHeaderLine('Last-Event-ID')));

        // Do not retain the database-backed PHP session lock between EventSource reconnects.
        service('session')->close();

        try {
            $batch = Services::jobConsoleService()->batchForViewer(
                $id,
                (int) $viewer['id'],
                $this->isAdministrator($viewer),
                $after,
            );
        } catch (JobNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->response
            ->setHeader('Content-Type', 'text/event-stream; charset=UTF-8')
            ->setHeader('Cache-Control', 'no-cache, no-store, max-age=0')
            ->setHeader('X-Accel-Buffering', 'no')
            ->setHeader('Content-Encoding', 'identity')
            ->setBody((new ServerSentEventEncoder())->encode($batch));
    }

    public function cancel(string $id): RedirectResponse
    {
        $id     = (int) $id;
        $viewer = $this->viewer();

        try {
            Services::jobQueueService()->requestCancellation(
                $id,
                (int) $viewer['id'],
                $this->request->getIPAddress(),
                $this->isAdministrator($viewer),
            );
        } catch (JobNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (JobException $e) {
            return redirect()->to(site_url('jobs/' . $id))->with('error', $e->getMessage());
        }

        return redirect()->to(site_url('jobs/' . $id))->with('success', 'Cancellation has been requested.');
    }

    /** @return array<string,mixed> */
    private function viewer(): array
    {
        $viewer = Services::authService()->currentUser();
        if (! is_array($viewer) || ! isset($viewer['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $viewer;
    }

    /** @param array<string,mixed> $viewer */
    private function isAdministrator(array $viewer): bool
    {
        return in_array('administrator', $viewer['roles'] ?? [], true);
    }

    private function cursor(mixed $value): int
    {
        if (! is_string($value) || $value === '' || preg_match('/^\d{1,18}$/', $value) !== 1) {
            return 0;
        }

        return (int) $value;
    }
}
