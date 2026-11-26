<?php

declare(strict_types=1);

namespace Snowdog\Menu\Model\NodeType;

use Magento\Framework\Profiler;
use Snowdog\Menu\Model\Menu\Node\Image\File as NodeImage;
use Snowdog\Menu\Model\TemplateResolver;

class CategoryChild extends AbstractNode
{
    /**
     * @var TemplateResolver
     */
    private $templateResolver;

    /**
     * @param Profiler $profiler
     * @param NodeImage $nodeImage
     * @param TemplateResolver $templateResolver
     */
    public function __construct(
        Profiler $profiler,
        NodeImage $nodeImage,
        TemplateResolver $templateResolver
    ) {
        $this->templateResolver = $templateResolver;

        parent::__construct($profiler, $nodeImage);
    }

    /**
     * @inheritDoc
     */
    public function fetchConfigData()
    {
        $this->profiler->start(__METHOD__);

        $data = [
            'snowMenuNodeCustomTemplates' => [
                'defaultTemplate' => 'category_child',
                'options' => $this->getNodeTemplateOptions(),
                'message' => __('Template not found'),
            ],
            'snowMenuSubmenuCustomTemplates' => [
                'defaultTemplate' => 'sub_menu',
                'options' => $this->templateResolver->getCustomTemplateOptions('sub_menu'),
                'message' => __('Template not found'),
            ],
        ];

        $this->profiler->stop(__METHOD__);

        return $data;
    }

    /**
     * Get category_child templates plus legacy category templates not overridden by a category_child one
     *
     * @return array
     */
    private function getNodeTemplateOptions(): array
    {
        $options = $this->templateResolver->getCustomTemplateOptions('category_child');
        $optionIds = array_column($options, 'id');
        $categoryOptions = array_slice(
            $this->templateResolver->getCustomTemplateOptions('category'),
            1
        );

        foreach ($categoryOptions as $option) {
            if (in_array($option['id'], $optionIds, true)) {
                continue;
            }

            $options[] = [
                'label' => (string) __('%1 (category template)', $option['id']),
                'id' => $option['id'],
            ];
        }

        return $options;
    }

    /**
     * @inheritDoc
     */
    public function fetchData(array $nodes, $storeId)
    {
        return [];
    }
}
