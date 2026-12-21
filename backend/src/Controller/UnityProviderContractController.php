<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\UnityProviderContractInput;
use App\Dto\UnityProviderContractListQuery;
use App\Dto\UnityProviderContractMeterInput;
use App\Entity\Meter;
use App\Entity\RentalObject;
use App\Entity\UnityProviderContract;
use App\Entity\User;
use App\Service\RegistryRestoration;
use App\Service\UnityProviderContractService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Договоры коммунальных поставщиков')]
final class UnityProviderContractController extends AbstractController
{
    #[Route('/api/unity-provider-contracts', methods: ['GET'])]
    #[OA\Get(description: 'Фильтры unityProviderId, unityId, status (all/active/suspended/finished), withMeters объединяются до пагинации. withMeters учитывает только установленные общие приборы этого объекта и поставщика; при unityId прибор должен относиться к выбранной коммуникации. Набор коммуникаций без ограничений охватывает все типы.', summary: 'Договоры коммунальных поставщиков, с сохранением прежних')]
    #[OA\Response(response: 200, description: 'Договоры', content: new OA\JsonContent(ref: '#/components/schemas/UnityProviderContractList'))]
    public function list(
        #[MapQueryString(validationFailedStatusCode: 422)]
        UnityProviderContractListQuery $input,
        UnityProviderContractService $contracts
    ): JsonResponse
    {
        if ($input->showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json($contracts->list($input));
    }

    #[Route('/api/objects/{objectId}/unity-provider-contracts', requirements: ['objectId' => '\d+'], methods: ['GET'])]
    #[OA\Get(description: 'Те же объединяемые фильтры unityProviderId, unityId, status, withMeters в пределах указанного объекта.', summary: 'Договоры коммунальных поставщиков объекта')]
    #[OA\Response(response: 200, description: 'Договоры', content: new OA\JsonContent(ref: '#/components/schemas/UnityProviderContractList'))]
    public function forObject(
        #[MapEntity(id: 'objectId')]
        RentalObject $object,
        #[MapQueryString(validationFailedStatusCode: 422)]
        UnityProviderContractListQuery $input,
        UnityProviderContractService $contracts
    ): JsonResponse
    {
        if ($input->showDeleted) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');
        }

        return $this->json($contracts->list($input, $object->getId()));
    }

    #[Route('/api/unity-provider-contracts/{id}', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(summary: 'Карточка договора коммунального поставщика')]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/UnityProviderContract'))]
    public function show(int $id, UnityProviderContractService $contracts): JsonResponse
    {
        return $this->json($contracts->present($contracts->findForDisplay($id)));
    }

    #[Route('/api/unity-provider-contracts', methods: ['POST'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Post(description: 'Один поставщик, одна коммуникация в unityIds, необязательный meterId. Свободный прибор устанавливается на объекте атомарно с сохранением договора. Дополнительные приборы подключаются через /{id}/meters.', summary: 'Создать договор коммунального поставщика')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: UnityProviderContractInput::class)))]
    #[OA\Response(response: 201, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/UnityProviderContract'))]
    public function create(
        #[MapRequestPayload(acceptFormat: 'json')]
        UnityProviderContractInput $input,
        UnityProviderContractService $contracts
    ): JsonResponse
    {
        if (null !== $input->meterId) {
            $this->denyAccessUnlessGranted('METER_INSTALL');
        }

        return $this->json($contracts->present($contracts->save($input, legacyMeterField: null !== $input->meterId, canInstall: $this->isGranted('METER_INSTALL'))), 201);
    }

    #[Route('/api/unity-provider-contracts/{id}', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Put(summary: 'Изменить договор, включая признак приостановки')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: UnityProviderContractInput::class)))]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/UnityProviderContract'))]
    public function update(
        #[MapEntity(id: 'id')]
        UnityProviderContract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        UnityProviderContractInput $input,
        #[CurrentUser]
        User $actor,
        UnityProviderContractService $contracts,
        Request $request,
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->save(
            $input, $contract, $actor, $request->getPayload()->has('meterId'), $this->isGranted('METER_INSTALL'),
        )));
    }

    #[Route('/api/unity-provider-contracts/{id}/meters', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('METER_INSTALL')]
    #[OA\Post(description: 'Устанавливает выбранный счётчик с сохранённой датой следующей поверки.', summary: 'Установить свободный счётчик по договору поставщика')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: UnityProviderContractMeterInput::class)))]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/UnityProviderContract'))]
    public function attachMeter(
        #[MapEntity(id: 'id')]
        UnityProviderContract $contract,
        #[MapRequestPayload(acceptFormat: 'json')]
        UnityProviderContractMeterInput $input,
        UnityProviderContractService $contracts,
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->attachMeter($contract, $input)));
    }

    #[Route('/api/unity-provider-contracts/{id}/meters/{meterId}', requirements: ['id' => '\d+', 'meterId' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('SUPPLIER_CONTRACT_METER_DETACH')]
    #[OA\Delete(summary: 'Снять счётчик с объекта и убрать его из договора поставщика')]
    #[OA\Response(response: 200, description: 'Договор', content: new OA\JsonContent(ref: '#/components/schemas/UnityProviderContract'))]
    public function detachMeter(
        #[MapEntity(id: 'id')]
        UnityProviderContract $contract,
        #[MapEntity(id: 'meterId')]
        Meter $meter,
        UnityProviderContractService $contracts,
    ): JsonResponse
    {
        return $this->json($contracts->present($contracts->detachMeter($contract, $meter)));
    }

    #[Route('/api/unity-provider-contracts/{id}', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[IsGranted('RENTAL_REGISTRY_EDIT')]
    #[OA\Delete(description: 'Помечает договор удалённым и снимает его счётчики с объекта. Приборы, показания, поверки и история договора сохраняются.', summary: 'Пометить запись удалённой')]
    #[OA\Response(response: 204, description: 'Поставлена пометка удаления')]
    #[OA\Response(ref: '#/components/responses/Conflict', response: 409)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    public function remove(
        #[MapEntity(id: 'id')]
        UnityProviderContract $record,
        UnityProviderContractService $records
    ): Response
    {
        $records->remove($record);

        return new Response(status: 204);
    }

    #[Route('/api/unity-provider-contracts/{id}/restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[OA\Post(description: 'Восстанавливает договор без прежних привязок счётчиков.', summary: 'Восстановить удалённую запись')]
    #[OA\Response(response: 204, description: 'Запись активна')]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: 403)]
    #[OA\Response(response: 409, description: 'Восстановлению препятствуют связанные записи')]
    public function restore(
        int $id,
        RegistryRestoration $restoration
    ): Response
    {
        $restoration->restore(UnityProviderContract::class, $id);

        return new Response(null, 204);
    }
}
