<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ObjectEgrnFile;
use App\Entity\RentalObject;
use App\Entity\User;
use App\Service\ObjectEgrnFileService;
use App\Service\RegistryRestoration;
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
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/objects/{objectId}/egrn', requirements: ['objectId' => '\d+', 'id' => '\d+'])]
#[OA\Tag(name: 'Объекты: ЕГРН')]
final class ObjectEgrnFileController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(summary: 'Документы ЕГРН объекта по убыванию даты')]
    #[OA\Response(response: 200, description: 'Список документов', content: new OA\JsonContent(ref: '#/components/schemas/ObjectEgrnFileList'))]
    public function list(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        #[CurrentUser]
        User $user,
        ObjectEgrnFileService $files,
        #[MapQueryParameter]
        bool $showDeleted = false,
        #[MapQueryParameter]
        ?string $sort = null
    ): JsonResponse
    {
        if ($showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json(['items' => array_map(fn (ObjectEgrnFile $file) => $this->present($file, $user), $files->list($object, $showDeleted, $sort))]);
    }

    #[Route('', methods: ['POST'])]
    #[OA\Post(summary: 'Добавить документ ЕГРН')]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(ref: '#/components/schemas/ObjectEgrnUpload')))]
    #[OA\Response(response: 201, description: 'Документ сохранён', content: new OA\JsonContent(ref: '#/components/schemas/ObjectEgrnFile'))]
    public function upload(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        #[CurrentUser]
        User $user,
        Request $request,
        ObjectEgrnFileService $files
    ): JsonResponse
    {
        $upload = $request->files->get('file');
        $file = $files->store($object, $user, $request->request->getString('date'), $upload instanceof UploadedFile ? $upload : null);

        return $this->json($this->present($file, $user), 201);
    }

    #[Route('/{id}', methods: ['GET'])]
    #[OA\Get(summary: 'Скачать документ ЕГРН')]
    #[OA\Response(response: 200, description: 'Содержимое файла, в том числе при скрытой строке в таблице')]
    public function download(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        int $id,
        ObjectEgrnFileService $files
    ): BinaryFileResponse
    {
        $file = $files->getForDownload($object, $id);
        $response = $this->file($files->path($file), $file->name, ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $response->headers->set('Content-Type', 'application/octet-stream');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setPrivate();

        return $response;
    }

    #[Route('/{id}', methods: ['DELETE'])]
    #[OA\Delete(summary: 'Удалить документ ЕГРН (автор или администратор)')]
    #[OA\Response(response: 204, description: 'Документ удалён')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function delete(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        #[MapEntity(mapping: ['id' => 'id', 'objectId' => 'object'])]
        ObjectEgrnFile $file,
        #[CurrentUser]
        User $user,
        ObjectEgrnFileService $files
    ): Response
    {
        if (!$file->canDelete($user, $this->isGranted('ROLE_ADMIN'))) {
            throw $this->createAccessDeniedException();
        }
        $files->delete($file);

        return new Response(null, 204);
    }

    private function present(ObjectEgrnFile $file, User $user): array
    {
        return [...($file->isDeleted() ? ['isDeleted' => true] : []), 'id' => $file->getId(), 'date' => $file->date->format('Y-m-d'), 'name' => $file->name, 'canDelete' => $file->canDelete($user, $this->isGranted('ROLE_ADMIN'))];
    }

    #[Route('/{id}/restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Post(summary: 'Восстановить удалённую запись')]
    #[OA\Response(response: 204, description: 'Запись активна')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 409, description: 'Восстановлению препятствуют связанные записи')]
    public function restore(
        int $id,
        int $objectId,
        RegistryRestoration $restoration
    ): Response
    {
        $restoration->restore(ObjectEgrnFile::class, $id, $objectId);

        return new Response(null, 204);
    }
}
