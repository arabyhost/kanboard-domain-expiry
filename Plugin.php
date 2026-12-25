<?php

namespace Kanboard\Plugin\DomainExpiry;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Translator;
use Kanboard\Plugin\DomainExpiry\Action\DomainDueDate;

class Plugin extends Base
{
    public function initialize()
    {
        $this->actionManager->register(new DomainDueDate($this->container));
        $this->template->hook->attach('template:task:details:third-column', 'DomainExpiry:task/domain');
    }

    public function onStartup()
    {
        Translator::load($this->languageModel->getCurrentLanguage(), __DIR__.'/Locale');
    }

    public function getClasses()
    {
        return ['Plugin\DomainExpiry\Model' => ['DomainExpiryModel']];
    }

    public function getPluginName()
    {
        return 'DomainExpiry';
    }

    public function getPluginDescription()
    {
        return t('Sets the due date of a task to the day its domain name expires, read from the registry');
    }

    public function getPluginAuthor()
    {
        return 'ArabyHost';
    }

    public function getPluginVersion()
    {
        return '1.0.0';
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/arabyhost/kanboard-domain-expiry';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.40';
    }
}
