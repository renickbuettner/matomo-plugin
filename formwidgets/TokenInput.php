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

    /** As stored, before the form writes into the model */
    private string $tokenBefore = '';
    private string $addressBefore = '';

    public function init()
    {
        $this->tokenBefore = $this->storedToken();
        $this->addressBefore = (string) $this->model->remote_url;
        // Not in getSaveValue(): October does not call it if the request leaves the field out
        $this->model->bindEvent('model.beforeValidate', fn () => $this->keepTokenWithItsServer());
    }

    public function render()
    {
        return $this->makePartial('token', [
            'name' => $this->getFieldName(),
            'removeName' => $this->removeName(),
            'isStored' => $this->storedToken() !== '',
        ]);
    }

    /** An empty input keeps the stored token. */
    public function getSaveValue($value)
    {
        if ($this->isRemoved()) {
            return '';
        }

        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? $this->storedToken() : $value;
    }

    /** The stored token is only for the server it was entered for. Another one could just collect it. */
    private function keepTokenWithItsServer(): void
    {
        if ($this->isRemoved()) {
            $this->model->{$this->valueFrom} = '';

            return;
        }

        $typed = post(implode('.', HtmlHelper::nameToArray($this->getFieldName())));
        $server = static fn ($address) => preg_match('#^[a-z]+://[^/?\#]*#i', trim((string) $address), $match) ? mb_strtolower($match[0]) : '';
        $now = $server($this->model->remote_url);

        // Without an address nothing is sent. The next one is asked about again
        if ($this->tokenBefore !== '' && (!is_string($typed) || trim($typed) === '') && $now !== '' && $now !== $server($this->addressBefore)) {
            throw new ValidationException([$this->valueFrom => trans('renick.matomo::lang.backend.settings.auth_token.enter_again')]);
        }
    }

    private function isRemoved(): bool
    {
        return (bool) post(implode('.', HtmlHelper::nameToArray($this->removeName())));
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
