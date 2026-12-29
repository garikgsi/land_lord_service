<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ObjectTaxFileNameInput;
use App\Entity\Fileable;
use App\Entity\RentalObject;
use App\Entity\User;
use App\Security\ObjectTaxVoter;
use App\Service\FileableService;
use App\Service\ObjectTaxFileService;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/objects/{objectId<\d+>}/taxes/{objectTaxId<\d+>}/files')]
#[OA\Tag(name: 'Имущественные начисления: файлы')]
final class ObjectTaxFileController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(summary: 'Файлы имущественного обязательства')]
    #[OA\Response(response: 200, description: 'Вложения и право загрузки и переименования', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxFileList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function list(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        ObjectTaxFileService $files
    ): JsonResponse
    {
        return $this->json([
            'items' => array_map($this->present(...), $files->list($object, $objectTaxId)),
            'canUpload' => $this->isGranted(ObjectTaxVoter::MANAGE_FILES),
        ]);
    }

    #[Route('', methods: ['POST'])]
    #[IsGranted(ObjectTaxVoter::MANAGE_FILES)]
    #[OA\Post(summary: 'Загрузить файл имущественного обязательства', description: 'Юрист, бухгалтер, администратор или суперадминистратор. Любой тип файла, до 20 МБ.')]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(ref: '#/components/schemas/ObjectTaxFileUpload')))]
    #[OA\Response(response: 201, description: 'Файл сохранён', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxFile'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(response: 413, description: 'Размер запроса превышает ограничение веб-сервера')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function upload(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        #[CurrentUser]
        User $actor,
        Request $request,
        ObjectTaxFileService $files
    ): JsonResponse
    {
        $upload = $request->files->get('file');
        $name = $request->request->has('name') ? $request->request->getString('name') : null;
        $file = $files->store($object, $objectTaxId, $actor, $upload instanceof UploadedFile ? $upload : null, $name);

        return $this->json($this->present($file), Response::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}/name', methods: ['PUT'])]
    #[IsGranted(ObjectTaxVoter::MANAGE_FILES)]
    #[OA\Put(summary: 'Переименовать файл имущественного обязательства', description: 'Юрист, бухгалтер, администратор или суперадминистратор. Сохранённое расширение подставляется автоматически.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxFileNameInput'))]
    #[OA\Response(response: 200, description: 'Файл с обновлённым именем', content: new OA\JsonContent(ref: '#/components/schemas/ObjectTaxFile'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function rename(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        int $id,
        #[MapRequestPayload(acceptFormat: 'json')]
        ObjectTaxFileNameInput $input,
        ObjectTaxFileService $files
    ): JsonResponse
    {
        return $this->json($this->present($files->rename($object, $objectTaxId, $id, $input->name)));
    }

    #[Route('/{id<\d+>}', methods: ['GET'])]
    #[OA\Get(summary: 'Скачать файл имущественного обязательства')]
    #[OA\Response(response: 200, description: 'Содержимое файла. Сохранённое имя передаётся в Content-Disposition.', content: new OA\MediaType(mediaType: 'application/octet-stream', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: 404)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function download(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $objectTaxId,
        int $id,
        ObjectTaxFileService $files,
        FileableService $storage
    ): BinaryFileResponse
    {
        $file = $files->getForDownload($object, $objectTaxId, $id);
        $response = $this->file($storage->path($file), $file->originalName, ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setPrivate();

        return $response;
    }

    /** @return array{id: int|null, name: string, sizeBytes: int|null, createdAt: string} */
    private function present(Fileable $file): array
    {
        return [
            'id' => $file->getId(),
            'name' => $file->originalName,
            'sizeBytes' => $file->sizeBytes,
            'createdAt' => $file->createdAt->format(DATE_ATOM),
        ];
    }
}
