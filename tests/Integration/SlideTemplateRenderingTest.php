<?php

declare( strict_types = 1 );

namespace ModernTimeline\Tests\Integration;

use Closure;
use MediaWiki\MainConfigNames;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Title\Title;
use SMW\MediaWiki\Outputs;
use SMW\Parser\RecursiveTextProcessor;
use SMW\Query\QueryProcessor;
use SMW\Tests\SMWIntegrationTestCase;

/**
 * Needs the database for the pages the query finds and for the slide templates.
 *
 * @covers \ModernTimeline\ModernTimelinePrinter
 * @covers \ModernTimeline\TimelinePresenter
 * @covers \ModernTimeline\SlidePresenter\TemplateSlidePresenter
 * @group Database
 */
class SlideTemplateRenderingTest extends SMWIntegrationTestCase {

	private const TIMELINE = '{{#ask: [[Has date::+]] |?Has date |format=moderntimeline |template=Timeline slide }}';

	public function addDBDataOnce(): void {
		parent::addDBDataOnce();

		$this->editPage( 'Property:Has date', '{{#set: Has type=Date }}' );
		$this->editPage( 'Event one', '{{#set: Has date=2026-01-01 }}' );
		$this->editPage( 'Template:Timeline slide', 'Slide about {{{title}}}' );
		$this->editPage( 'Template:Raw HTML slide', '<html><b>Raw slide</b></html>' );
		$this->editPage( 'Template:Gallery slide', "<gallery>\nFile:Timeline slide.png\n</gallery>" );
		$this->editPage( 'Template:Slide without annotations', '[[SMW::off]]Slide[[SMW::on]]' );
	}

	protected function setUp(): void {
		parent::setUp();

		Outputs::reset();
	}

	/**
	 * @dataProvider timelineOnPageProvider
	 */
	public function testPageRecordsSlideTemplateAsUsed( string $timeline ): void {
		$output = $this->getServiceContainer()->getParserFactory()->create()->parse(
			$timeline,
			Title::newFromText( 'Timeline page' ),
			ParserOptions::newFromAnon()
		);

		$this->assertContains( 'Template:Timeline slide', $this->getUsedTemplates( $output ) );
	}

	public static function timelineOnPageProvider(): iterable {
		yield 'query' => [ self::TIMELINE ];
		yield 'deferred query' => [ str_replace( ' }}', ' |@deferred }}', self::TIMELINE ) ];
	}

	/**
	 * @return string[]
	 */
	private function getUsedTemplates( ParserOutput $output ): array {
		return array_map(
			static fn ( array $link ) => Title::newFromLinkTarget( $link['link'] )->getPrefixedText(),
			$output->getLinkList( ParserOutputLinkTypes::TEMPLATE )
		);
	}

	public function testVisualEditorParsesPageWithSlideTemplate(): void {
		// A VisualEditor request parses the page with Parsoid before anything has used the shared parser.
		$this->setService( 'Parser', $this->getServiceContainer()->getParserFactory()->create() );
		$options = ParserOptions::newFromAnon();
		$options->setUseParsoid();

		$output = $this->getServiceContainer()->getParsoidParserFactory()->create()->parse(
			self::TIMELINE,
			Title::newFromText( 'Timeline page' ),
			$options
		);

		$this->assertStringContainsString( 'modern_timeline_outer_div', $output->getContentHolderText() );
	}

	/**
	 * @dataProvider queryWithoutPageParserProvider
	 */
	public function testSlideWithoutPageParserShowsRawHtmlAsError( int $context, Closure $prepareQueryParser ): void {
		$this->overrideConfigValue( MainConfigNames::RawHtml, true );
		$this->setUserLang( 'qqx' );
		$queryParser = $this->getServiceContainer()->getParserFactory()->create();
		$prepareQueryParser( $queryParser );

		$this->assertStringContainsString(
			'(rawhtml-notallowed)',
			$this->getTimelineText( $this->renderTimeline( 'Raw HTML slide', $context, $queryParser ) )
		);
	}

	public static function queryWithoutPageParserProvider(): iterable {
		yield 'special page that a page transcludes, such as Special:FacetedSearch' => [
			QueryProcessor::SPECIAL_PAGE,
			static fn ( Parser $parser ) => self::startParse( $parser, Parser::OT_HTML )
		];
		yield 'query with a parser that never parsed' => [
			QueryProcessor::INLINE_QUERY,
			static fn ( Parser $parser ) => null
		];
		yield 'query with a parser that preprocesses, as for Parsoid' => [
			QueryProcessor::INLINE_QUERY,
			static fn ( Parser $parser ) => self::startParse( $parser, Parser::OT_PREPROCESS )
		];
		yield 'query with a parser whose parse is over' => [
			QueryProcessor::INLINE_QUERY,
			static fn ( Parser $parser ) => $parser->parse(
				'Earlier page',
				Title::newFromText( 'Earlier page' ),
				ParserOptions::newFromAnon()
			)
		];
	}

	private static function startParse( Parser $parser, int $outputType ): void {
		$parser->startExternalParse( Title::newFromText( 'Timeline page' ), ParserOptions::newFromAnon(), $outputType );
	}

	private function renderTimeline( string $template, int $context, Parser $queryParser ): ParserOutput {
		QueryProcessor::setRecursiveTextProcessor( new RecursiveTextProcessor( $queryParser ) );

		[ $query, $params ] = QueryProcessor::getQueryAndParamsFromFunctionParams(
			[ '[[Has date::+]]', '?Has date', 'format=moderntimeline', 'template=' . $template ],
			SMW_OUTPUT_HTML,
			$context,
			false
		);

		$output = new ParserOutput( QueryProcessor::getResultFromQuery( $query, $params, SMW_OUTPUT_HTML, $context ) );
		Outputs::commitToParserOutput( $output );

		return $output;
	}

	private function getTimelineText( ParserOutput $output ): string {
		return $output->getContentHolderText() . implode( $output->getHeadItems() );
	}

	public function testSpecialAskKeepsStylesOfSlide(): void {
		$output = $this->renderTimeline(
			'Gallery slide',
			QueryProcessor::SPECIAL_PAGE,
			$this->getServiceContainer()->getParserFactory()->create()
		);

		$this->assertContains( 'mediawiki.page.gallery.styles', $output->getModuleStyles() );
	}

	public function testSpecialAskLoadsTimelineWhenSlideTurnsAnnotationsOff(): void {
		$output = $this->renderTimeline(
			'Slide without annotations',
			QueryProcessor::SPECIAL_PAGE,
			$this->getServiceContainer()->getParserFactory()->create()
		);

		$this->assertContains( 'ext.modern.timeline', $output->getModules() );
	}

}
