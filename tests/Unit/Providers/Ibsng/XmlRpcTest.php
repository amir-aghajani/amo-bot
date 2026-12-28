<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Ibsng;

use App\Modules\Providers\Drivers\Ibsng\XmlRpc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * XML-RPC written and read by hand, against the two sides of IBSng's: Python's xmlrpclib, whose layout the answers here
 * have, and the calls of the panel's own web pages.
 */
final class XmlRpcTest extends TestCase
{
    public function testACallIsItsMethodAndOneStructEachValueByItsType(): void
    {
        self::assertSame(
            '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>user.updateUserAttrs</methodName><params><param><value><struct>'
            . '<member><name>user_id</name><value><string>12</string></value></member>'
            . '<member><name>attrs</name><value><struct><member><name>multi_login</name><value><int>2</int></value></member></struct></value></member>'
            . '<member><name>to_del_attrs</name><value><array><data><value><string>lock</string></value></data></array></value></member>'
            . '<member><name>kill</name><value><boolean>1</boolean></value></member>'
            . '<member><name>save</name><value><boolean>0</boolean></value></member>'
            . '</struct></value></param></params></methodCall>',
            XmlRpc::call('user.updateUserAttrs', ['user_id' => '12', 'attrs' => ['multi_login' => 2], 'to_del_attrs' => ['lock'], 'kill' => true, 'save' => false]),
        );
    }

    /** An empty PHP array says neither; IBSng looks its conditions up by name and walks its lists. */
    public function testAnEmptyObjectIsAStructAndAnEmptyArrayAList(): void
    {
        $call = XmlRpc::call('m', ['conds' => (object) [], 'to_del_attrs' => []]);

        self::assertStringContainsString('<name>conds</name><value><struct></struct></value>', $call);
        self::assertStringContainsString('<name>to_del_attrs</name><value><array><data></data></array></value>', $call);
        self::assertStringContainsString('<param><value><struct></struct></value></param>', XmlRpc::call('group.listGroups', []));
    }

    public function testANumberPastTheProtocolsGoesAsText(): void
    {
        self::assertStringContainsString('<int>2147483647</int>', XmlRpc::call('m', ['n' => 2_147_483_647]));
        self::assertStringContainsString('<string>2147483648</string>', XmlRpc::call('m', ['n' => 2_147_483_648]));
    }

    public function testTextIsEscapedAndLosesWhatXmlCannotHold(): void
    {
        $call = XmlRpc::call('m', ['comment' => "علی <b> & \"c\"\x00\x0B\tend \xFF"]);

        self::assertStringContainsString("<string>علی &lt;b&gt; &amp; \"c\"\tend ?</string>", $call);
        self::assertTrue((new \DOMDocument())->loadXML($call));
    }

    /** `basic_info` and `attrs` as Marshaller.dumps() lays them out, every type of its among them. */
    public function testAnAnswerIsReadAsPythonWritesIt(): void
    {
        $body = "<?xml version='1.0'?>\n<methodResponse>\n<params>\n<param>\n<value><struct>\n<member>\n<name>101</name>\n<value><struct>\n"
            . "<member>\n<name>online_status</name>\n<value><boolean>0</boolean></value>\n</member>\n"
            . "<member>\n<name>attrs</name>\n<value><struct>\n<member>\n<name>comment</name>\n<value><string>علی &lt;a&gt; &amp; b</string></value>\n</member>\n"
            . "<member>\n<name>empty</name>\n<value><string></string></value>\n</member>\n</struct></value>\n</member>\n"
            . "<member>\n<name>credit</name>\n<value><double>1.00</double></value>\n\n</member>\n"
            . "<member>\n<name>owner_id</name>\n<value><int>0</int></value>\n</member>\n"
            . "<member>\n<name>bare</name>\n<value>as it is </value>\n</member>\n"
            . "<member>\n<name>ids</name>\n<value><array><data>\n<value><int>7</int></value>\n<value><array><data>\n</data></array></value>\n</data></array></value>\n</member>\n"
            . "</struct></value>\n</member>\n</struct></value>\n</param>\n</params>\n</methodResponse>\n";

        self::assertSame([
            'value' => [101 => ['online_status' => false, 'attrs' => ['comment' => 'علی <a> & b', 'empty' => ''], 'credit' => 1.0, 'owner_id' => 0, 'bare' => 'as it is ', 'ids' => [7, []]]],
            'fault' => null,
        ], XmlRpc::answer($body));
        self::assertTrue(XmlRpc::answers($body));
    }

    public function testAFaultGivesItsWordsAlone(): void
    {
        self::assertSame(
            ['value' => null, 'fault' => 'INCORRECT_PASSWORD|Incorrect password'],
            XmlRpc::answer("<?xml version='1.0'?>\n<methodResponse>\n<fault>\n<value><struct>\n<member>\n<name>faultCode</name>\n<value><int>1</int></value>\n</member>\n<member>\n<name>faultString</name>\n<value><string>INCORRECT_PASSWORD|Incorrect password</string></value>\n</member>\n</struct></value>\n</fault>\n</methodResponse>\n"),
        );
    }

    public function testCharactersByNumberAndTheFiveNamesOfXmlAreRead(): void
    {
        self::assertSame("<>&\"' A س", self::said('&lt;&gt;&amp;&quot;&apos; &#65; &#x633;'));
        self::assertSame('&lt;', self::said('&amp;lt;'), 'once');
        self::assertSame('a?', self::said("a\xFF"), 'a comment cut inside a letter, as an old panel may keep one');
    }

    /** Nothing an answer names is expanded or fetched: a document type, and any entity but XML's own, refuse the whole of it. */
    #[DataProvider('hostile')]
    public function testNoEntityIsEverExpanded(string $body): void
    {
        $this->expectExceptionObject(new \UnexpectedValueException('Not a whole XML-RPC answer.'));

        XmlRpc::answer($body);
    }

    /** @return iterable<string, array{string}> */
    public static function hostile(): iterable
    {
        $file = 'file:///' . str_replace('\\', '/', __FILE__);
        $answer = static fn(string $text): string => "<methodResponse><params><param><value><string>{$text}</string></value></param></params></methodResponse>";

        yield 'an external entity' => ["<?xml version='1.0'?><!DOCTYPE r [<!ENTITY x SYSTEM \"{$file}\">]>" . $answer('&x;')];
        yield 'one that grows' => ["<?xml version='1.0'?><!DOCTYPE r [<!ENTITY a \"aaaa\"><!ENTITY b \"&a;&a;\">]>" . $answer('&b;')];
        yield 'a document type alone' => ["<?xml version='1.0'?><!DOCTYPE r SYSTEM \"http://evil.example/r.dtd\">" . $answer('x')];
        yield 'an entity nobody declared' => [$answer('&x;')];
        yield 'a name of an entity cut' => [$answer('a & b')];
        yield 'a character there is none of' => [$answer('&#1114112;')];
        yield 'an included file' => ['<methodResponse xmlns:xi="http://www.w3.org/2001/XInclude"><xi:include href="' . $file . '"/></methodResponse>'];
    }

    #[DataProvider('broken')]
    public function testAnAnswerThatIsNotWholeIsNone(string $body): void
    {
        $this->expectException(\UnexpectedValueException::class);

        XmlRpc::answer($body);
    }

    /** @return iterable<string, array{string}> */
    public static function broken(): iterable
    {
        $of = static fn(string $value): string => "<methodResponse><params><param>{$value}</param></params></methodResponse>";

        yield 'nothing' => [''];
        yield 'cut in a value' => ["<?xml version='1.0'?>\n<methodResponse>\n<params>\n<param>\n<value><struct>\n<member>\n<name>normal_pass"];
        yield 'cut at its end' => [substr($of('<value><int>1</int></value>'), 0, -3)];
        yield 'more after it' => [$of('<value><int>1</int></value>') . '<p>'];
        yield 'a number that is none' => [$of('<value><int>one</int></value>')];
        yield 'a number past what PHP holds' => [$of('<value><int>99999999999999999999</int></value>')];
        yield 'a switch that is neither' => [$of('<value><boolean>2</boolean></value>')];
        yield 'a type there is none of' => [$of('<value><blob>x</blob></value>')];
        yield 'text beside a type' => [$of('<value>x<int>1</int></value>')];
        yield 'a fault without its words' => ['<methodResponse><fault><value><struct></struct></value></fault></methodResponse>'];
        yield 'lists in lists without end' => [$of(str_repeat('<value><array><data>', 50) . str_repeat('</data></array></value>', 50))];
    }

    public function testAPageIsNoAnswerAndOneCutShortIs(): void
    {
        self::assertFalse(XmlRpc::answers("<?xml version='1.0'?><!DOCTYPE html><html></html>"));
        self::assertFalse(XmlRpc::answers('{"result":true}'));
        self::assertFalse(XmlRpc::answers(''));
        self::assertFalse(XmlRpc::answers("\n"));
        self::assertFalse(XmlRpc::answers('<html>'));
        self::assertFalse(XmlRpc::answers('<methodResponses>'));
        foreach (['<', '<?xm', "<?xml version='1", "<?xml version='1.0'?>\n", "<?xml version='1.0'?>\n<methodResp", '<methodResponse', "<?xml version='1.0'?>\n<methodResponse>\n<par"] as $cut) {
            self::assertTrue(XmlRpc::answers($cut), $cut);
        }
    }

    private static function said(string $text): mixed
    {
        return XmlRpc::answer("<methodResponse><params><param><value><string>{$text}</string></value></param></params></methodResponse>")['value'];
    }
}
