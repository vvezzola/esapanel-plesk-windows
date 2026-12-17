<?php

/**
 * Esapanel in the menu of the administrator of Plesk: under "Links to Additional Services" in the Service Provider view,
 * beside the other extensions in the Power User view, whose menu the customers have too.
 */
class Modules_Esapanel_CustomButtons extends pm_Hook_CustomButtons
{
    /**
     * @return list<array<string, mixed>>
     */
    public function getButtons(): array
    {
        $button = [
            'title' => 'Esapanel',
            'description' => pm_Locale::lmsg('menuDescription'),
            'icon' => pm_Context::getBaseUrl() . 'images/esapanel-menu.svg',
            'link' => pm_Context::getActionUrl('index', 'index'),
        ];
        $buttons = [['place' => self::PLACE_ADMIN_NAVIGATION, 'section' => self::SECTION_NAV_ADDITIONAL] + $button];

        if (pm_Session::isExist() && pm_Session::getClient()->isAdmin()) {
            $buttons[] = ['place' => self::PLACE_HOSTING_PANEL_NAVIGATION, 'section' => self::SECTION_NAV_ADDITIONAL] + $button;
        }

        return $buttons;
    }
}
