<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\Providers\OrganisationDomains;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

final class OrganisationDomainsTest extends TestCase {
	private function domains(string $value): OrganisationDomains {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $app === 'fadenstack_agent' && $key === 'organisation_domains' ? $value : $default);
		return new OrganisationDomains($config);
	}

	public function testConfiguredDomainsAreTrimmedWithoutALeadingAtOrDotAndInLowerCase(): void {
		self::assertSame(['example.com', 'partner.org', 'sub.example.net'], $this->domains('[" @Example.COM ", ".Partner.org", "sub.example.net", "", 7, null]')->configured());
		foreach (['', 'not json', '{"a":"example.com"}', '"example.com"', '[["example.com"]]'] as $malformed) {
			self::assertSame([], $this->domains($malformed)->configured(), $malformed);
		}
	}

	public function testARecipientsDomainIsReadAfterTheLastAt(): void {
		self::assertSame('example.com', OrganisationDomains::domainOf('Bob <bob@Example.COM> '));
		self::assertSame('example.com', OrganisationDomains::domainOf('"a@b" <bob@example.com>'));
		self::assertSame('mail.example.com', OrganisationDomains::domainOf('bob@MAIL.example.com'));
		foreach (['bob', 'bob@', 'bob@a.', 'bob@ab', 'bob@localhost', 'bob@.com', 'bob@exa mple.com', "bob@example.\u{00A0}com"] as $unknown) {
			self::assertNull(OrganisationDomains::domainOf($unknown), $unknown);
		}
		self::assertSame('x.y', OrganisationDomains::domainOf('bob@x.y'), 'Longer than two characters, a dot after the first.');
	}

	public function testInsideMeansTheDomainOrASubdomainOfIt(): void {
		$inside = ['example.com'];
		self::assertTrue(OrganisationDomains::inside('example.com', $inside));
		self::assertTrue(OrganisationDomains::inside('eu.mail.example.com', $inside));
		self::assertFalse(OrganisationDomains::inside('badexample.com', $inside));
		self::assertFalse(OrganisationDomains::inside('example.com.attacker.org', $inside));
		self::assertFalse(OrganisationDomains::inside('com', $inside));
	}

	public function testTheLineIsNeededForNoRecipientsAnUnknownAddressOrAnyoneOutside(): void {
		$domains = $this->domains('["@partner.org"]');
		$sender = 'alice@example.com';
		self::assertTrue($domains->lineNeeded([], $sender), 'No recipients yet.');
		self::assertFalse($domains->lineNeeded(['bob@example.com', 'carol@eu.example.com', 'dan@partner.org'], $sender), 'The sender\'s own domain, a subdomain, a configured domain.');
		self::assertTrue($domains->lineNeeded(['bob@example.com', 'eve@elsewhere.net'], $sender), 'One outside recipient (Bcc counts the same).');
		self::assertTrue($domains->lineNeeded(['bob@example.com', 'not-an-address'], $sender), 'An address that cannot be read.');
		self::assertTrue($domains->lineNeeded(['bob@example.com.attacker.org'], $sender));
	}

	public function testWithoutConfiguredDomainsOnlyTheSendersOwnDomainIsInside(): void {
		$domains = $this->domains('');
		self::assertFalse($domains->lineNeeded(['bob@Example.com'], 'alice@example.com'));
		self::assertTrue($domains->lineNeeded(['bob@partner.org'], 'alice@example.com'));
		self::assertTrue($domains->lineNeeded(['bob@example.com'], 'not an address'), 'An unknown sender makes nobody inside.');
	}
}
