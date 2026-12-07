<?php

declare(strict_types=1);

namespace Snowdog\Menu\Service\Menu;

use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Message\ManagerInterface;
use Snowdog\Menu\Api\Data\MenuInterface;
use Snowdog\Menu\Api\Data\NodeInterface;
use Snowdog\Menu\Api\NodeRepositoryInterface;
use Snowdog\Menu\Model\Menu\Node\Image\File as NodeImageFile;
use Snowdog\Menu\Model\Menu\Node\Image\Node as ImageNode;
use Snowdog\Menu\Model\Menu\Node\Validator as NodeValidator;
use Snowdog\Menu\Model\Menu\NodeFactory;
use Snowdog\Menu\Service\Menu\Nodes as MenuNodes;

class SaveRequestProcessor
{
    /**
     * Request payload key for the image height.
     *
     * The admin node editor sends the height as "image_height", while the DB column
     * (and NodeInterface::IMAGE_HEIGHT) is historically spelled "image_heigth".
     *
     * @var string
     */
    private const REQUEST_IMAGE_HEIGHT = 'image_height';

    /**
     * @var ManagerInterface
     */
    private $messageManager;

    /**
     * @var NodeRepositoryInterface
     */
    private $nodeRepository;

    /**
     * @var NodeImageFile
     */
    private $nodeImageFile;

    /**
     * @var ImageNode
     */
    private $imageNode;

    /**
     * @var NodeValidator
     */
    private $nodeValidator;

    /**
     * @var NodeFactory
     */
    private $nodeFactory;

    /**
     * @var MenuNodes
     */
    private $menuNodes;

    public function __construct(
        ManagerInterface $messageManager,
        NodeRepositoryInterface $nodeRepository,
        NodeImageFile $nodeImageFile,
        ImageNode $imageNode,
        NodeValidator $nodeValidator,
        NodeFactory $nodeFactory,
        MenuNodes $menuNodes
    ) {
        $this->messageManager = $messageManager;
        $this->nodeRepository = $nodeRepository;
        $this->nodeImageFile = $nodeImageFile;
        $this->imageNode = $imageNode;
        $this->nodeValidator = $nodeValidator;
        $this->nodeFactory = $nodeFactory;
        $this->menuNodes = $menuNodes;
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    public function saveData(MenuInterface $menu, array $nodes = []): void
    {
        $existingNodes = [];
        $nodesToDelete = [];

        foreach ($this->menuNodes->getList($menu) as $node) {
            $existingNodes[$node->getId()] = $node;
        }

        foreach ($existingNodes as $nodeId => $node) {
            $nodesToDelete[$nodeId] = true;
        }

        $nodes = $this->convertTree($nodes, '#');
        $nodeMap = [];
        $invalidNodes = [];

        foreach ($nodes as $node) {
            $nodeId = $node['id'];

            if (!$this->validateNode($node)) {
                $invalidNodes[$nodeId] = $node;
            }

            if (isset($existingNodes[$nodeId])) {
                unset($nodesToDelete[$nodeId]);
                $nodeMap[$nodeId] = $existingNodes[$nodeId];
                continue;
            }

            if (!isset($invalidNodes[$nodeId])) {
                $nodeObject = $this->nodeFactory->create();
                $nodeObject->setMenuId($menu->getMenuId());
                $nodeObject = $this->nodeRepository->save($nodeObject);
                $nodeMap[$nodeId] = $nodeObject;
            }
        }

        $nodesToDeleteIds = array_keys($nodesToDelete);
        $nodesToDeleteImages = $this->imageNode->getNodeListImages($nodesToDeleteIds);

        foreach ($nodesToDeleteIds as $nodeId) {
            $this->nodeRepository->deleteById($nodeId);

            if (isset($nodesToDeleteImages[$nodeId])) {
                $this->nodeImageFile->delete($nodesToDeleteImages[$nodeId]);
            }
        }

        $path = ['#' => 0];

        foreach ($nodes as $node) {
            $parents = array_keys($path);
            $parent = array_pop($parents);

            while ($parent != $node['parent']) {
                array_pop($path);
                $parent = array_pop($parents);
            }

            if (isset($invalidNodes[$node['id']])) {
                if (!isset($existingNodes[$node['id']])) {
                    $path[$node['id']] = 0;
                    continue;
                }

                // Reset the invalid node content and save the rest of the node new data.
                // An error message will be printed to ask the user to fix the invalid node content.
                $node['content'] = $nodeMap[$node['id']]->getContent();
            }

            $nodeObject = $nodeMap[$node['id']];

            $this->processNodeObject($nodeObject, $node, $menu, $path, $nodeMap);
            $this->nodeRepository->save($nodeObject);

            $path[$node['parent']]++;
            $path[$node['id']] = 0;
        }
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    public function processNodeObject(
        NodeInterface $nodeObject,
        array $nodeData,
        MenuInterface $menu,
        array $path,
        array $nodeMap
    ): void {
        $level = count($path) - 1;
        $position = $path[$nodeData['parent']];

        $nodeObject->setParentId($nodeData['parent'] != '#' ? $nodeMap[$nodeData['parent']]->getId() : null);
        $nodeObject->setType($nodeData['type']);

        if (isset($nodeData['classes'])) {
            $nodeObject->setClasses($nodeData['classes']);
        }

        if (array_key_exists('content', $nodeData)) {
            $nodeObject->setContent($nodeData['content']);
        }

        if (isset($nodeData['target'])) {
            $nodeObject->setTarget($nodeData['target']);
        }

        $nodeTemplate = null;
        if (isset($nodeData['node_template']) && $nodeData['type'] != $nodeData['node_template']) {
            $nodeTemplate = $nodeData['node_template'];
        }

        $submenuTemplate = null;
        if (isset($nodeData['submenu_template']) && $nodeData['submenu_template'] != 'sub_menu') {
            $submenuTemplate = $nodeData['submenu_template'];
        }

        $nodeObject->setNodeTemplate($nodeTemplate);
        $nodeObject->setSubmenuTemplate($submenuTemplate);
        $nodeObject->setMenuId($menu->getMenuId());
        $nodeObject->setTitle($nodeData['title']);
        $nodeObject->setIsActive($nodeData['is_active'] ?? '0');
        $nodeObject->setHideIfEmpty($nodeData['hide_if_empty'] ?? '0');
        $nodeObject->setLevel((string) $level);
        $nodeObject->setPosition((string) $position);

        $this->processImageParameters($nodeData, $nodeObject);

        $nodeObject->setSelectedItemId($nodeData['selected_item_id'] ?? null);
        $nodeObject->setCustomerGroups($nodeData[NodeInterface::CUSTOMER_GROUPS] ?? null);
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private function processImageParameters(array $nodeData, NodeInterface &$nodeObject): void
    {
        $nodeObject->setImageAltText($nodeData[NodeInterface::IMAGE_ALT_TEXT] ?? null);

        if (empty($nodeData[NodeInterface::IMAGE])) {
            $nodeObject->setImageWidth(null);
            $nodeObject->setImageHeight(null);
            $nodeObject->setImage(null);

            if ($nodeObject->getImage()) {
                $this->nodeImageFile->delete($nodeObject->getImage());
            }

            return;
        }

        if (!$nodeObject->getImage()) {
            $nodeObject->setImage($nodeData[NodeInterface::IMAGE]);
        }

        [$imageWidth, $imageHeight] = $this->resolveImageDimensions($nodeData);

        if (!empty($imageWidth)) {
            $nodeObject->setImageWidth($imageWidth);
        }

        if (!empty($imageHeight)) {
            $nodeObject->setImageHeight($imageHeight);
        }
    }

    /**
     * Resolve node image width and height.
     *
     * Submitted values take precedence; the image's natural size is used only to fill a missing value.
     *
     * @param array $nodeData
     * @return array [width, height]
     */
    private function resolveImageDimensions(array $nodeData): array
    {
        $imageWidth = $nodeData[NodeInterface::IMAGE_WIDTH] ?? null;
        $imageHeight = $nodeData[self::REQUEST_IMAGE_HEIGHT] ?? $nodeData[NodeInterface::IMAGE_HEIGHT] ?? null;

        if (!empty($imageWidth) && !empty($imageHeight)) {
            return [$imageWidth, $imageHeight];
        }

        try {
            $imageSize = $this->nodeImageFile->getImageSize($nodeData[NodeInterface::IMAGE]);
        } catch (\Exception $e) {
            $imageSize = null;
        }

        if (empty($imageSize)) {
            return [$imageWidth, $imageHeight];
        }

        return [
            !empty($imageWidth) ? $imageWidth : $imageSize[0],
            !empty($imageHeight) ? $imageHeight : $imageSize[1],
        ];
    }

    /**
     * @param int|string $parent
     */
    private function convertTree(array $nodes, $parent): array
    {
        $convertedTree = [];

        foreach ($nodes as $node) {
            $node['parent'] = $parent;
            $convertedTree[] = $node;
            // TODO: Refactor this code, to not merge arrays inside forEach
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge.ForeachArrayMerge
            $convertedTree = array_merge($convertedTree, $this->convertTree($node['columns'], $node['id']));
        }

        return $convertedTree;
    }

    private function validateNode(array $node): bool
    {
        try {
            $this->nodeValidator->validate($node);
            $result = true;
        } catch (ValidatorException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
            $result = false;
        }

        return $result;
    }
}
