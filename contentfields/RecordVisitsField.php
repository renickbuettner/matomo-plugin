<?php namespace Renick\Matomo\ContentFields;

use October\Contracts\Element\FormElement;
use October\Contracts\Element\ListElement;
use Renick\Matomo\Classes\Pages\VisitsColumn;
use Tailor\Classes\ContentFieldBase;

/**
 * The visits of a page in a Tailor blueprint. Without this class Tailor would add a column to the table for the field.
 */
class RecordVisitsField extends ContentFieldBase
{
    public function defineFormField(FormElement $form, $context = null)
    {
        $form->addFormField($this->fieldName, $this->label)->useConfig($this->config);
    }

    /** Only if the blueprint asks for a column. */
    public function defineListColumn(ListElement $list, $context = null)
    {
        if (!$this->column) {
            return;
        }

        $list->defineColumn($this->fieldName, $this->label)
            ->shortLabel($this->shortLabel)
            ->useConfig((is_array($this->column) ? $this->column : []) + ['address' => $this->address, 'sortable' => false])
            ->displayAs(VisitsColumn::TYPE);
    }

    /** Nothing to check, and nothing to copy to other sites. */
    public function extendModel($model)
    {
    }
}
