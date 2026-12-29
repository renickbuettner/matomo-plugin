<?php namespace Renick\Matomo\FormWidgets;

use Backend\Classes\FormWidgetBase;
use October\Rain\Html\Helper as HtmlHelper;
use ValidationException;

/**
 * Input for the token. The browser only learns whether one is stored, never the token itself. The form also needs the field
 * "remote_url", the address the token is for.
 */
class TokenInput extends FormWidgetBase
{
    protected $defaultAlias = 'matomotoken';

    public function render()
    {
        return $this->makePartial('token', [
            'name' => $this->getFieldName(),
            'removeName' => $this->removeName(),
            'isStored' => $this->storedToken() !== '',
        ]);
    }

    /** An empty input keeps the stored token, but only for the server it was entered for. Another one could just collect it. */
    public function getSaveValue($value)
    {
        if (post(implode('.', HtmlHelper::nameToArray($this->removeName())))) {
            return '';
        }

        $value = is_string($value) ? trim($value) : '';

        if ($value === '' && $this->storedToken() !== '' && $this->isForAnotherServer()) {
            throw new ValidationException([$this->valueFrom => trans('renick.matomo::lang.backend.settings.auth_token.enter_again')]);
        }

        return $value === '' ? $this->storedToken() : $value;
    }

    private function isForAnotherServer(): bool
    {
        $address = post(implode('.', HtmlHelper::nameToArray($this->formField->arrayName . '[remote_url]')));
        $server = static fn ($address) => preg_match('#^[a-z]+://[^/?\#]*#i', trim((string) $address), $match) ? mb_strtolower($match[0]) : '';

        // Without an address nothing is sent. The next one is asked about again
        return is_string($address) && $server($address) !== '' && $server($address) !== $server($this->model->remote_url);
    }

    private function storedToken(): string
    {
        return (string) $this->model->{$this->valueFrom};
    }

    private function removeName(): string
    {
        return preg_replace('/\]?$/', '_remove$0', $this->getFieldName(), 1);
    }
}
