<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\RegistryListQuery;
use App\Dto\ContractorInput;
use App\Entity\Contractor;
use App\Service\RegistryRestoration;
use App\Service\ContractorService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Приборы учёта')]
final class ContractorController extends AbstractController
{
    private const string BASE = '/api/contractors';
    private const string LEGACY = '/api/unity-providers';

    #[Route(self::BASE, methods: ['GET'])]
    #[Route(self::LEGACY, methods: ['GET'])]
    #[OA\Get(summary: 'Поставщики и получатели имущественных платежей')]
    #[OA\Response(response: 200, description: 'Список записей', content: new OA\JsonContent(ref: '#/components/schemas/ContractorList'))]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: 401)]
    public function list(
        #[MapQueryString]
        RegistryListQuery $input,
        ContractorService $records
    ): JsonResponse
    {
        if ($input->showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json($records->list($input));
    }

    #[Route(self::BASE.'/{id}', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[Route(self::LEGACY.'/{id}', requirements: ['id' => '\\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Карточка поставщика')]
    #[OA\Response(response: 200, description: 'Запись', content: new OA\JsonContent(ref: '#/components/schemas/Contractor'))]
    public function show(
        #[MapEntity(id: 'id')]
        Contractor $record,
        ContractorService $records
    ): JsonResponse
    {
        return $this->json($records->present($record));
    }

    #[Route(self::BASE, methods: ['POST'])]
    #[Route(self::LEGACY, methods: ['POST'])]
    #[IsGranted('METER_EDIT')]
    #[OA\Post(description: 'Только администратор; остальные роли просматривают.', summary: 'Создать поставщика')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ContractorInput::class)))]
    #[OA\Response(response: 201, description: 'Создано', content: new OA\JsonContent(ref: '#/components/schemas/Contractor'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function create(
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractorInput $input,
        ContractorService $records
    ): JsonResponse
    {
        return $this->json($records->present($records->save($input)), 201);
    }

    #[Route(self::BASE.'/{id}', requirements: ['id' => '\\d+'], methods: ['PUT'])]
    #[Route(self::LEGACY.'/{id}', requirements: ['id' => '\\d+'], methods: ['PUT'])]
    #[IsGranted('METER_EDIT')]
    #[OA\Put(description: 'Только администратор; остальные роли просматривают.', summary: 'Изменить поставщика')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ContractorInput::class)))]
    #[OA\Response(response: 200, description: 'Сохранено', content: new OA\JsonContent(ref: '#/components/schemas/Contractor'))]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function update(
        #[MapEntity(id: 'id')]
        Contractor $record,
        #[MapRequestPayload(acceptFormat: 'json')]
        ContractorInput $input,
        ContractorService $records
    ): JsonResponse
    {
        return $this->json($records->present($records->save($input, $record)));
    }

    #[Route(self::BASE.'/{id}', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[Route(self::LEGACY.'/{id}', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[IsGranted('METER_EDIT')]
    #[OA\Delete(description: 'Ставит пометку удаления без физического удаления строки. Запись исчезает из рабочих списков; связи и история сохраняются.', summary: 'Пометить запись удалённой')]
    #[OA\Response(response: 204, description: 'Поставлена пометка удаления')]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function remove(
        #[MapEntity(id: 'id')]
        Contractor $record,
        ContractorService $records
    ): Response
    {
        $records->remove($record);

        return new Response(status: 204);
    }

    #[Route(self::BASE.'/{id}/restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[Route(self::LEGACY.'/{id}/restore', requirements: ['id' => '\d+'], methods: ['POST'])]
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
        $restoration->restore(Contractor::class, $id);

        return new Response(null, 204);
    }
}
