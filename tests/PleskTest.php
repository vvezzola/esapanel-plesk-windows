<?php

/**
 * The XML API of Plesk, in memory: the answer of each request, with the shapes of Plesk 18.0.83.
 */
class pm_ApiRpc
{
    /** @var array<string, string> the inside of the answer, by request */
    public static $answers = [];

    public static function getService(): self
    {
        return new self();
    }

    public function call(string $request): SimpleXMLElement
    {
        if (! isset(self::$answers[$request])) {
            throw new Exception('unexpected request ' . $request);
        }

        return new SimpleXMLElement('<packet>' . self::$answers[$request] . '</packet>');
    }
}

/**
 * The licence of Plesk: with the resellers, unless a test takes them away.
 */
class pm_License
{
    /** @var bool */
    public static $resellers = true;

    /**
     * @return mixed
     */
    public function getProperty(string $name)
    {
        return $name === 'can-manage-resellers' ? self::$resellers : null;
    }
}

/**
 * A Plesk with the customer rossi of the administrator, the reseller verdihost and the customer bianchi of verdihost.
 */
function plesk_with_a_reseller(): Modules_Esapanel_Plesk
{
    pm_ApiRpc::$answers = [
        '<customer><get><filter/><dataset><gen_info/></dataset></get></customer>' => '<customer><get>'
            . '<result><status>ok</status><id>2</id><data><gen_info><cname>Rossi Srl</cname><pname>Mario</pname><login>rossi</login><status>0</status><email>rossi@example.org</email><owner-login>admin</owner-login></gen_info></data></result>'
            . '<result><status>ok</status><id>3</id><data><gen_info><cname/><pname>Bianchi</pname><login>bianchi</login><status>0</status><email>bianchi@example.org</email><owner-login>verdihost</owner-login></gen_info></data></result>'
            . '</get></customer>',
        '<reseller><get><filter/><dataset><gen-info/></dataset></get></reseller>' => '<reseller><get>'
            . '<result><status>ok</status><id>4</id><data><gen-info><cname>Verdi Hosting</cname><pname>Verdi</pname><login>verdihost</login><status>0</status><email>verdi@example.org</email></gen-info></data></result>'
            . '</get></reseller>',
        '<service-plan><get><filter/></get></service-plan>' => '<service-plan><get>'
            . '<result><status>ok</status><id>1</id><name>Gold</name><owner-login>admin</owner-login><guid>guid-gold</guid></result>'
            . '</get></service-plan>',
        '<service-plan><get><filter/><owner-login>verdihost</owner-login></get></service-plan>' => '<service-plan><get>'
            . '<result><status>ok</status><id>2</id><name>Verdi Base</name><guid>guid-verdi</guid></result>'
            . '</get></service-plan>',
    ];

    return new Modules_Esapanel_Plesk();
}

function test_the_owners_of_subscriptions_are_the_customers_of_anybody_and_the_resellers(): void
{
    $customers = plesk_with_a_reseller()->customers();

    same([2 => ['Rossi Srl', 'admin'], 3 => ['Bianchi', 'verdihost'], 4 => ['Verdi Hosting', 'admin']], array_map(fn (array $customer) => [$customer['name'], $customer['owner']], $customers));
    same('verdi@example.org', $customers[4]['email']);
}

function test_a_plesk_without_resellers_has_only_its_customers_and_the_plans_of_the_administrator(): void
{
    $plesk = plesk_with_a_reseller();
    pm_ApiRpc::$answers['<reseller><get><filter/><dataset><gen-info/></dataset></get></reseller>'] = '<reseller><get><result><status>ok</status></result></get></reseller>';

    same([2, 3], array_keys($plesk->customers()));
    same(['guid-gold'], array_keys($plesk->plans()));
}

function test_the_plans_are_those_of_the_administrator_and_of_every_reseller(): void
{
    same([
        'guid-gold' => ['guid' => 'guid-gold', 'name' => 'Gold', 'owner' => ''],
        'guid-verdi' => ['guid' => 'guid-verdi', 'name' => 'Verdi Base', 'owner' => 'Verdi Hosting'],
    ], plesk_with_a_reseller()->plans());
}

function test_the_plans_of_a_reseller_that_cannot_be_read_stop_the_reading(): void
{
    $plesk = plesk_with_a_reseller();
    pm_ApiRpc::$answers['<service-plan><get><filter/><owner-login>verdihost</owner-login></get></service-plan>'] = '<service-plan><get><result><status>error</status><errcode>1006</errcode><errtext>Permission denied</errtext></result></get></service-plan>';

    fails(function () use ($plesk) {
        $plesk->plans();
    }, 'Permission denied');
}

function test_a_subscription_that_cannot_be_read_stops_the_reading_instead_of_looking_removed(): void
{
    $plesk = plesk_with_a_reseller();
    $request = '<webspace><get><filter/><dataset><gen_info/><subscriptions/></dataset></get></webspace>';
    pm_ApiRpc::$answers[$request] = '<webspace><get><result><status>error</status><errcode>1023</errcode><errtext>Internal error</errtext></result></get></webspace>';

    fails(function () use ($plesk) {
        $plesk->subscriptions();
    }, 'Internal error');

    pm_ApiRpc::$answers[$request] = '<webspace><get><result><status>error</status><errcode>1013</errcode><errtext>Not found</errtext></result></get></webspace>';
    same([], $plesk->subscriptions(), 'none at all is not an error');
}

function test_a_refused_list_of_resellers_means_none_only_on_an_edition_without_them(): void
{
    $plesk = plesk_with_a_reseller();
    pm_ApiRpc::$answers['<reseller><get><filter/><dataset><gen-info/></dataset></get></reseller>'] = '<reseller><get><result><status>error</status><errcode>1006</errcode><errtext>Not licensed</errtext></result></get></reseller>';

    fails(function () use ($plesk) {
        $plesk->customers();
    }, 'Not licensed');

    pm_License::$resellers = false;

    try {
        same([[2, 3], ['guid-gold']], [array_keys($plesk->customers()), array_keys($plesk->plans())]);
    } finally {
        pm_License::$resellers = true;
    }
}

function test_a_plesk_without_domains_has_no_subscriptions_and_no_zones(): void
{
    // Plesk 18.0.83 on Windows answers an empty list with a result without an id, not with "object not found".
    pm_ApiRpc::$answers = [
        '<webspace><get><filter/><dataset><gen_info/><subscriptions/></dataset></get></webspace>' => '<webspace><get><result><status>ok</status></result></get></webspace>',
        '<webspace><get><filter/><dataset><gen_info/></dataset></get></webspace>' => '<webspace><get><result><status>ok</status></result></get></webspace>',
        '<site><get><filter/><dataset><gen_info/></dataset></get></site>' => '<site><get><result><status>ok</status></result></get></site>',
        '<site-alias><get><filter/></get></site-alias>' => '<site-alias><get><result><status>ok</status></result></get></site-alias>',
    ];
    $plesk = new Modules_Esapanel_Plesk();

    same([], $plesk->subscriptions());
    same([], $plesk->domains());
    same([], $plesk->nameServersBySubscription());
}
