<?php namespace Renick\Matomo\FormWidgets;

use Backend\Classes\FormWidgetBase;
use Event;
use Renick\Matomo\Classes\Visits;

/**
 * Shows how often the page of the record was visited. Read only: the model needs no column for it.
 */
class RecordVisits extends FormWidgetBase
{
    public const TYPE = 'matomovisits';

    /** @var string|null address of the page, see RecordAddress */
    public $address;

    protected $defaultAlias = 'matomovisits';

    /** Without permission the whole field goes, not only the numbers. */
    public static function subscribe(): void
    {
        Event::listen('backend.form.extendFields', static function ($form) {
            foreach ($form->getFields() as $name => $field) {
                if ($field->type === self::TYPE && !Visits::areAllowed()) {
                    $form->removeField($name);
                }
            }
        });
    }

    public function init()
    {
        $this->fillFromConfig(['address']);

        // The form never takes a value of a disabled field, also if somebody posts one
        $this->formField->disabled = true;
    }

    public function render()
    {
        return Visits::render(Visits::forRecord($this->model, $this->address));
    }
}
