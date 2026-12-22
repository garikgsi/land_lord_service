<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ContractTypeInput;
use App\Dto\RegistryListQuery;
use App\Entity\ContractType;
use App\Entity\User;
use App\Service\ContractTypeService;
use App\Service\RegistryRestoration;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/contract-types')]
#[OA\Tag(name: 'Справочники договоров')]
final class ContractTypeController extends AbstractController
{
    #[Route('', methods: ['GET'])]
    #[OA\Get(description: 'Полный список по id ASC; query фильтрует по наименованию. Доступен всем вошедшим пользователям.', summary: 'Типы договоров')]
    #[OA\Response(response: 200, description: 'Справочник', content: new OA\JsonContent(ref: '#/components/schemas/ContractTypeList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function list(
        #[MapQueryString]
        RegistryListQuery $input,
        ContractTypeService $records
    ): JsonResponse
    {
        if ($input->showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json($records->list($input));
    }

    #[Route('/{id}', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'ContractType: отдельная запись')]
    #[OA\Response(response: 200, description: 'Запись', content: new OA\JsonContent(ref: '#/components/schemas/ContractType'))]
    public function show(
        #[MapEntity(id: 'id')]
        ContractType $record,
        ContractTypeService $records
    ): JsonResponse
    {
        return $this->json($records->present($record, includeAreaLock: true));
    }

    #[Route('', methods: ['POST'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Post(description: 'Включить признак «Указывать площадь» при создании может юрист или суперадминистратор.', summary: 'Создать тип договора')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractTypeInput'))]
    #[OA\Response(response: 201, description: 'Создана', content: new OA\JsonContent(ref: '#/components/schemas/ContractType'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function create(
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractTypeInput $input,
        #[CurrentUser]
        User $actor,
        ContractTypeService $records
    ): JsonResponse
    {
        return $this->json($records->present($records->save($input, $actor), includeAreaLock: true), 201);
    }

    #[Route('/{id}', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Put(description: 'Наименование изменяет юрист или администратор. Признак «Указывать площадь» меняет юрист или суперадминистратор, пока с типом не связан ни один договор, включая удалённые.', summary: 'Изменить тип договора')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ContractTypeInput'))]
    #[OA\Response(response: 200, description: 'Сохранена', content: new OA\JsonContent(ref: '#/components/schemas/ContractType'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    public function update(
        #[MapEntity(id: 'id')]
        ContractType $record,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractTypeInput $input,
        #[CurrentUser]
        User $actor,
        ContractTypeService $records
    ): JsonResponse
    {
        return $this->json($records->present($records->save($input, $actor, $record), includeAreaLock: true));
    }

    #[Route('/{id}', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Delete(description: 'Ставит пометку удаления без физического удаления строки. Запись исчезает из рабочих списков; связи и история сохраняются.', summary: 'Пометить запись удалённой')]
    #[OA\Response(response: 204, description: 'Поставлена пометка удаления')]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function remove(
        #[MapEntity(id: 'id')]
        ContractType $record,
        ContractTypeService $records
    ): Response
    {
        $records->remove($record);

        return new Response(status: 204);
    }

    #[Route('/{id}/restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Post(summary: 'Восстановить удалённую запись')]
    #[OA\Response(response: 204, description: 'Запись активна')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 409, description: 'Восстановлению препятствуют связанные записи')]
    public function restore(
        int $id,
        RegistryRestoration $restoration
    ): Response
    {
        $restoration->restore(ContractType::class, $id);

        return new Response(null, 204);
    }
}
