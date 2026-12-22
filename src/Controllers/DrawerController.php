<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DrawerService;
use TinyTickets\Services\WorkspacePluginService;

final class DrawerController
{
    public function __construct(
        private readonly DrawerService $drawers,
        private readonly AuthService $auth,
        private readonly WorkspacePluginService $plugins,
    ) {
    }

    public function listTemplates(Request $r): Response
    {
        return Response::json(['data' => $this->drawers->listTemplates($this->ctx())]);
    }

    public function createTemplate(Request $r): Response
    {
        return Response::json(['data' => $this->drawers->createTemplate($this->ctx(), $r->json())], 201);
    }

    public function updateTemplate(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->updateTemplate($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function deleteTemplate(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->deleteTemplate($this->ctx(), (string) $p['id'])]);
    }

    public function listComments(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->listComments($this->ctx(), (string) $p['id'])]);
    }

    public function createComment(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->createComment($this->ctx(), (string) $p['id'], $r->json())], 201);
    }

    public function resolveComment(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->setCommentResolved($this->ctx(), (string) $p['id'], true)]);
    }

    public function reopenComment(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->setCommentResolved($this->ctx(), (string) $p['id'], false)]);
    }

    public function deleteComment(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->deleteComment($this->ctx(), (string) $p['id'])]);
    }


    public function listManifests(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->listManifests($this->ctx(), (string) $p['id'])]);
    }

    public function createManifest(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->createManifest($this->ctx(), (string) $p['id'], $r->json())], 201);
    }

    public function showManifest(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->showManifest($this->ctx(), (string) $p['id'])]);
    }

    public function attachManifestPdf(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->attachManifestPdf($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function addManifestSignature(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->addManifestSignature($this->ctx(), (string) $p['id'], $r->json())], 201);
    }

    public function revokeManifestSignature(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->revokeManifestSignature($this->ctx(), (string) $p['id'], (string) $p['sigId'], $r->json())]);
    }

    public function revokeManifest(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->revokeManifest($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function verifyManifest(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->verifyManifest($this->ctx(), (string) $p['id'])]);
    }

    public function manifestPdf(Request $r, array $p): Response
    {
        $payload = $this->drawers->manifestPdf($this->ctx(), (string) $p['id']);
        $filename = $payload['filename'];
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'snapshot.pdf';
        $ascii = str_replace(['\\', '"'], ['_', "'"], $ascii);
        $download = ($r->queryString('download', '') ?? '') !== '';
        $disposition = sprintf("%s; filename=\"%s\"; filename*=UTF-8''%s", $download ? 'attachment' : 'inline', $ascii, rawurlencode($filename));
        return new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) $payload['sizeBytes'],
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ], $payload['bytes']);
    }

    public function manifestBundle(Request $r, array $p): Response
    {
        $bundle = $this->drawers->manifestBundle($this->ctx(), (string) $p['id']);
        $bytes = (string) json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $filename = 'drawer-manifest-' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $p['id']) . '.json';
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $bytes);
    }

    private function ctx()
    {
        $ctx = $this->auth->requireContext();
        $this->plugins->requireEnabled($ctx, WorkspacePluginService::DOC_DRAWER);
        return $ctx;
    }

    public function listDrawers(Request $r): Response
    {
        return Response::json(['data' => $this->drawers->listDrawers($this->ctx())]);
    }

    public function createDrawer(Request $r): Response
    {
        return Response::json(['data' => $this->drawers->createDrawer($this->ctx(), $r->json())], 201);
    }

    public function showDrawer(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->showDrawer($this->ctx(), (string) $p['id'])]);
    }

    public function updateDrawer(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->updateDrawer($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function archiveDrawer(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->archiveDrawer($this->ctx(), (string) $p['id'])]);
    }

    public function restoreDrawer(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->restoreDrawer($this->ctx(), (string) $p['id'])]);
    }

    public function archiveNode(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->setNodeArchived($this->ctx(), (string) $p['id'], true)]);
    }

    public function restoreNode(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->setNodeArchived($this->ctx(), (string) $p['id'], false)]);
    }

    public function updateAccess(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->updateAccess($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function workflow(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->workflow($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function createNode(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->createNode($this->ctx(), (string) $p['id'], $r->json())], 201);
    }

    public function showNode(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->showNode($this->ctx(), (string) $p['id'])]);
    }

    public function updateNode(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->updateNode($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function nodeAccess(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->nodeAccessView($this->ctx(), (string) $p['id'])]);
    }

    public function updateNodeAccess(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->updateNodeAccess($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function deleteNode(Request $r, array $p): Response
    {
        return Response::json(['data' => ['deleted' => $this->drawers->deleteNode($this->ctx(), (string) $p['id'])]]);
    }

    public function savePage(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->savePage($this->ctx(), (string) $p['id'], $r->json())], 201);
    }

    public function listRevisions(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->listRevisions($this->ctx(), (string) $p['id'])]);
    }

    public function showRevision(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->showRevision($this->ctx(), (string) $p['id'], (string) $p['revId'])]);
    }

    public function uploadImage(Request $r, array $p): Response
    {
        $ctx = $this->ctx();
        $file = $r->file('file');
        if ($file === null) {
            throw HttpException::validation(['file' => 'Choose an image to upload.']);
        }
        $result = $this->drawers->uploadImage($ctx, (string) $p['id'], $file, ['nodeId' => $r->formValue('nodeId')]);
        $result['contentUrl'] = $this->fileUrl($r, (string) $result['file']['id']);
        return Response::json(['data' => $result], 201);
    }

    public function uploadFile(Request $r, array $p): Response
    {
        $file = $r->file('file');
        if ($file === null) {
            throw HttpException::validation(['file' => 'Choose a file to upload.']);
        }
        $result = $this->drawers->uploadFileNode($this->ctx(), (string) $p['id'], $file, [
            'parentId' => $r->formValue('parentId'),
            'title' => $r->formValue('title'),
            'restricted' => $r->formValue('restricted') === '1',
        ]);
        return Response::json(['data' => $result], 201);
    }

    public function uploadFileVersion(Request $r, array $p): Response
    {
        $file = $r->file('file');
        if ($file === null) {
            throw HttpException::validation(['file' => 'Choose a file version to upload.']);
        }
        $result = $this->drawers->uploadFileVersion($this->ctx(), (string) $p['id'], $file);
        return Response::json(['data' => $result], 201);
    }

    public function drawerDiagram(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->drawerDiagram($this->ctx(), (string) $p['id'])]);
    }

    public function listDiagrams(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->drawers->listDrawerDiagrams($this->ctx(), (string) $p['id'])]);
    }

    public function fileContent(Request $r, array $p): Response
    {
        $payload = $this->drawers->fileContent($this->ctx(), (string) $p['id']);
        $file = $payload['file'];
        $bytes = $payload['bytes'];
        $filename = $file->filename;
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'file';
        $ascii = str_replace(['\\', '"'], ['_', "'"], $ascii);
        $download = ($r->queryString('download', '') ?? '') !== '';
        $disposition = sprintf("%s; filename=\"%s\"; filename*=UTF-8''%s", $download ? 'attachment' : 'inline', $ascii, rawurlencode($filename));
        $headers = [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->sizeBytes,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'private, max-age=3600',
        ];
        return new Response(200, $headers, $bytes);
    }

    private function fileUrl(Request $r, string $fileId): string
    {
        $base = rtrim($r->basePath, '/');
        return $base . '/api/drawer/files/' . rawurlencode($fileId) . '/content';
    }
}
