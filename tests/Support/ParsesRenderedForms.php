<?php

namespace Tests\Support;

/**
 * Reads control values out of a rendered Blade page so tests can assert what
 * the browser would actually see after a validation redirect, instead of
 * matching exact `<option ... selected>` markup that whitespace tweaks break.
 */
trait ParsesRenderedForms
{
    /** Value of the `selected` option inside the first element matching the XPath; null when none is selected. */
    private function selectedOption(string $html, string $xpath): ?string
    {
        $control = $this->control($html, $xpath);

        foreach ($control->getElementsByTagName('option') as $option) {
            if ($option->hasAttribute('selected')) {
                return $option->getAttribute('value');
            }
        }

        return null;
    }

    /** `value` attribute of the first element matching the XPath, or its text for a textarea. */
    private function fieldValue(string $html, string $xpath): ?string
    {
        $control = $this->control($html, $xpath);

        if ($control->hasAttribute('value')) {
            return $control->getAttribute('value');
        }

        return trim($control->textContent);
    }

    private function control(string $html, string $xpath): \DOMElement
    {
        libxml_use_internal_errors(true);

        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        $node = (new \DOMXPath($dom))->query($xpath)->item(0);

        $this->assertInstanceOf(\DOMElement::class, $node, "No element matches {$xpath}.");

        return $node;
    }
}
