<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Extension;

use SilverShop\AbandonedCart\Checkout\CartReminderCheckoutComponent;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\Terms;
use SilverShop\Checkout\Step\ContactDetails;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Page\CheckoutPage;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormField;
use SilverStripe\Security\Security;

/**
 * The tick box for the reminder emails ({@see CartReminderCheckoutComponent}) in core's checkout, under the email
 * address.
 *
 * One-page checkout: the component is in the form already (Injector `calls:`); its box is moved under the email
 * address. Stepped checkout: added once, on the step set in `CartRecoveryService.checkout_step`, as a component of the
 * step form, so core validates and saves it with the step. The same way as silvershop-suite/newsletter and
 * silvershop-suite/gift-wrap do it.
 *
 * The line under the box is linked to it (aria-describedby), so a screen reader reads it with the box.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class CheckoutReminderExtension extends Extension
{
    /**
     * The stepped checkout steps that can show the box.
     */
    private const STEPS = ['contactdetails', 'summary'];

    public function updateOrderForm($form): void
    {
        if ($form instanceof Form) {
            $this->placeUnderEmail($form);
        }
    }

    public function updateContactDetailsForm($form): void
    {
        if ($this->stepShowingBox() !== 'contactdetails' || !$form instanceof CheckoutForm) {
            return;
        }
        $config = $form->getConfig();
        if ($config->getComponentByType(CartReminderCheckoutComponent::class) === null) {
            $config->addComponent(CartReminderCheckoutComponent::create());

            // The form is built already: add the component's (namespaced) field and its saved value.
            $component = $config->getComponents()->last();
            $data = $component->getData($config->getOrder());
            foreach ($component->getFormFields($config->getOrder()) as $field) {
                $form->Fields()->push($field);
            }
            $form->loadDataFrom($data, Form::MERGE_IGNORE_FALSEISH);

            // After a refused submit core restores the posted values while building the form, before this field
            // existed: restore it too.
            $request = $form->getController()?->getRequest();
            $posted = $request?->hasSession()
                ? $request->getSession()->get(sprintf('FormInfo.%s.data', $form->FormName()))
                : null;
            if (is_array($posted)) {
                $form->loadDataFrom(array_intersect_key($posted, $data), Form::MERGE_IGNORE_FALSEISH);
            }
        }
        $this->placeUnderEmail($form);
    }

    /**
     * The summary step, for a member who skips the contact details: the component joins its config before core builds
     * the confirmation form, above the terms.
     */
    public function updateConfirmationComponentConfig($config): void
    {
        if ($this->stepShowingBox() !== 'summary' || !$config instanceof CheckoutComponentConfig) {
            return;
        }
        if ($config->getComponentByType(CartReminderCheckoutComponent::class) === null) {
            $config->addComponent(CartReminderCheckoutComponent::create(), Terms::class);
        }
    }

    public function updateConfirmationForm($form): void
    {
        if ($form instanceof Form) {
            $this->placeUnderEmail($form);
        }
    }

    /**
     * The step that shows the box in the stepped checkout: the configured `checkout_step`, with 'auto' the contact
     * details step (where the email address is asked) when the checkout shows it, else the summary step. '' when the
     * checkout doesn't ask.
     */
    private function stepShowingBox(): string
    {
        if (!CartRecoveryService::singleton()->asksAtCheckout()) {
            return '';
        }
        $step = (string) CartRecoveryService::config()->get('checkout_step');
        if ($step !== 'auto') {
            return in_array($step, self::STEPS, true) ? $step : '';
        }

        $steps = array_keys((array) CheckoutPage::config()->get('steps'));
        $skipped = ContactDetails::config()->get('skip_if_logged_in') && Security::getCurrentUser();

        return in_array('contactdetails', $steps, true) && !$skipped ? 'contactdetails' : 'summary';
    }

    /**
     * Right under the email address when the form has one, with the line under it linked to the box.
     */
    private function placeUnderEmail(Form $form): void
    {
        $box = null;
        $email = null;
        foreach ($form->Fields()->dataFields() as $field) {
            $name = (string) $field->getName();
            if ($field instanceof CheckboxField && $this->nameIs($name, CartReminderCheckoutComponent::FIELD)) {
                $box = $field;
            } elseif ($email === null && $this->nameIs($name, 'Email')) {
                $email = $field;
            }
        }
        if ($box === null) {
            return;
        }
        if ($email !== null) {
            $form->Fields()->insertAfter((string) $email->getName(), $box);
        }
        $this->describe($box);
    }

    private function nameIs(string $name, string $field): bool
    {
        return $name === $field || str_ends_with($name, '_' . $field);
    }

    /**
     * The line under the box gets an id, and the box points at it: any form template that shows the description
     * shows it with that id.
     */
    private function describe(FormField $box): void
    {
        $id = $box->ID() . '_hint';
        $box->setDescription(sprintf(
            '<span id="%s">%s</span>',
            Convert::raw2att($id),
            Convert::raw2xml(CartReminderCheckoutComponent::hint())
        ));
        $box->setAttribute('aria-describedby', $id);
    }
}
