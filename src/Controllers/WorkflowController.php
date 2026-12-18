<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\ApprovalService;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TaskService;

final class WorkflowController
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly ApprovalService $approvals,
        private readonly AuthService $auth,
    ) {
    }

    public function listTasks(Request $r): Response
    {
        return Response::json(['data' => $this->tasks->list($this->auth->requireContext(), $r->query)]);
    }

    public function showTask(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->tasks->show($this->auth->requireContext(), (string) $p['id'])]);
    }

    public function createTask(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        $task = $this->tasks->create($ctx, $r->json());
        return Response::json(['data' => $task], 201);
    }

    public function updateTask(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->tasks->update($this->auth->requireContext(), (string) $p['id'], $r->json())]);
    }

    public function completeTask(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->tasks->complete($this->auth->requireContext(), (string) $p['id'])]);
    }

    public function deleteTask(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->tasks->delete($this->auth->requireContext(), (string) $p['id'])]);
    }

    public function listApprovals(Request $r): Response
    {
        return Response::json(['data' => $this->approvals->list($this->auth->requireContext(), $r->query)]);
    }

    public function showApproval(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->approvals->show($this->auth->requireContext(), (string) $p['id'])]);
    }

    public function createApproval(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        $approval = $this->approvals->create($ctx, $r->json());
        return Response::json(['data' => $approval], 201);
    }

    public function decideApproval(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->approvals->decide($this->auth->requireContext(), (string) $p['id'], $r->json())]);
    }

    public function cancelApproval(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->approvals->cancel($this->auth->requireContext(), (string) $p['id'], $r->json())]);
    }
}
