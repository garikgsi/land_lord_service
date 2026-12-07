<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Contract;
use App\Entity\Fileable;
use App\Exception\InputException;
use App\Service\ContractFileService;
use App\Service\FileableService;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Договоры: файлы')]
final class ContractFileController extends AbstractController
{
    #[Route('/api/contracts/{id}/files', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'ContractFile list')]
    #[OA\Response(response: 200, description: 'Вложения', content: new OA\JsonContent(ref: '#/components/schemas/ContractFileList'))]
    public function list(
        #[MapEntity(id: 'id')]
        Contract $contract,
        ContractFileService $files,
        #[MapQueryParameter]
        bool $showDeleted = false,
        #[MapQueryParameter]
        ?string $sort = null
    ): JsonResponse
    {
        if ($showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json(['items' => array_map($this->present(...), $files->list($contract, $showDeleted, $sort))]);
    }

    #[Route('/api/contracts/{id}/files', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Post(summary: 'Прикрепить любой файл размером до 20 МБ')]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(ref: '#/components/schemas/ContractFileUpload')))]
    #[OA\Response(response: 201, description: 'Файл сохранён', content: new OA\JsonContent(ref: '#/components/schemas/ContractFile'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function upload(
        #[MapEntity(id: 'id')]
        Contract $contract,
        Request $request,
        ContractFileService $files
    ): JsonResponse
    {
        $upload = $request->files->get('file');
        if (!$upload instanceof UploadedFile) {
            throw new InputException('file', 'Выберите один файл для загрузки.');
        }

        return $this->json($this->present($files->store($contract, $upload)), 201);
    }

    #[Route('/api/contract-files/{id}', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Скачать вложение с Bearer-авторизацией')]
    #[OA\Response(response: 200, description: 'Содержимое файла, в том числе при скрытой строке в таблице')]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function download(
        int $id,
        ContractFileService $files,
        FileableService $storage,
    ): BinaryFileResponse
    {
        $file = $files->get($id, showDeleted: true);
        $response = new BinaryFileResponse($storage->path($file));
        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->originalName);
        $response->setPrivate();

        return $response;
    }

    #[Route('/api/contract-files/{id}', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Delete(summary: 'Удалить вложение; юрист или администратор')]
    #[OA\Response(response: 204, description: 'Удалено')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function delete(
        int $id,
        ContractFileService $files,
        FileableService $storage,
    ): JsonResponse
    {
        $storage->markDeleted($files->get($id));

        return $this->json(null, 204);
    }

    #[Route('/api/contract-files/{id}/restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Post(summary: 'Восстановить удалённую запись')]
    #[OA\Response(response: 204, description: 'Запись активна')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 409, description: 'Восстановлению препятствуют связанные записи')]
    public function restore(
        int $id,
        ContractFileService $files
    ): Response
    {
        $files->restore($id);

        return new Response(null, 204);
    }

    private function present(Fileable $file): array
    {
        return [
            ...($file->isDeleted() ? ['isDeleted' => true] : []),
            'id' => $file->getPublicId(),
            'name' => $file->originalName,
            'sizeBytes' => $file->sizeBytes,
            'createdAt' => $file->createdAt->format(DATE_ATOM),
        ];
    }
}
