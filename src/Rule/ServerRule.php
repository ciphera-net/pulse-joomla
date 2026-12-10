<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.pulseanalytics
 *
 * @copyright   (C) 2026 Ciphera BV <https://ciphera.net>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\System\PulseAnalytics\Rule;

use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormRule;
use Joomla\Plugin\System\PulseAnalytics\TagBuilder;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Validates the "Self-hosted server" field: empty, or an https origin.
 *
 * Found through the `addruleprefix` attribute on the field in
 * pulseanalytics.xml, so `validate="server"` loads this class. When it returns
 * false, Joomla shows the field's `message` string in the plugin form and keeps
 * what was typed.
 *
 * @since  1.2.0
 */
final class ServerRule extends FormRule
{
    /**
     * Method to test the value.
     *
     * @param   \SimpleXMLElement  $element  The SimpleXMLElement object representing the `<field>` tag for the form field object.
     * @param   mixed              $value    The form field value to validate.
     * @param   ?string            $group    The field name group control value.
     * @param   ?Registry          $input    An optional Registry object with the entire data set to validate against the entire form.
     * @param   ?Form              $form     The form object for which the field is being tested.
     *
     * @return  boolean  True if the value is valid, false otherwise.
     *
     * @since   1.2.0
     */
    public function test(\SimpleXMLElement $element, $value, $group = null, ?Registry $input = null, ?Form $form = null)
    {
        return TagBuilder::normalizeServer((string) $value) !== null;
    }
}
