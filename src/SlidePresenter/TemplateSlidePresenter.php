<?php

declare( strict_types = 1 );

namespace ModernTimeline\SlidePresenter;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use ModernTimeline\ResultFacade\PropertyValueCollection;
use ModernTimeline\ResultFacade\Subject;
use SMW\DataItems\DataItem;
use SMW\DataValueFactory;
use SMW\MediaWiki\Outputs;

class TemplateSlidePresenter implements SlidePresenter {

	private ?Parser $ownParser = null;

	public function __construct(
		private string $templateName,
		private ?Parser $pageParser
	) {
	}

	public function getText( Subject $subject ): string {
		if ( $this->pageParser !== null ) {
			return $this->pageParser->recursiveTagParseFully( $this->getTemplateText( $subject ) );
		}

		return $this->renderWithOwnParser( $this->getTemplateText( $subject ) );
	}

	private function renderWithOwnParser( string $wikitext ): string {
		$parser = $this->getOwnParser();
		$html = $parser->recursiveTagParseFully( $wikitext );

		// Semantic MediaWiki adds what it collects, such as modules, to the page, and its annotation parser can move
		// what it collected so far into the output of this parser.
		Outputs::requireFromParserOutput( $parser->getOutput() );

		foreach ( $parser->getOutput()->getModuleStyles() as $style ) {
			Outputs::requireStyle( $style );
		}

		return $html;
	}

	private function getOwnParser(): Parser {
		$this->ownParser ??= $this->newOwnParser();

		return $this->ownParser;
	}

	private function newOwnParser(): Parser {
		$options = ParserOptions::newFromAnon();
		// Anyone can write the query on Special:Ask, and with it the template name.
		$options->setAllowUnsafeRawHtml( false );

		$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
		$parser->startExternalParse( null, $options, Parser::OT_HTML );

		return $parser;
	}

	public function getTemplateText( Subject $subject ): string {
		return '{{' . implode( '|', $this->getTemplateSegments( $subject ) ) . '}}';
	}

	private function getTemplateSegments( Subject $subject ): array {
		return array_merge(
			[
				$this->templateName,
				$this->parameter( 'title', $subject->getWikiPage()->getTitle()->getFullText() )
			],
			array_map(
				function( PropertyValueCollection $pvc ) {
					return $this->parameter(
						$pvc->getPrintRequest()->getText( null ) ?? '',
						$pvc->getDataItems() === [] ? '' : $this->dataItemToText( $pvc->getDataItems()[0] )
					);
				},
				$subject->getPropertyValueCollections()->toArray()
			)
		);
	}

	private function dataItemToText( DataItem $dataItem ): string {
		// Template parameters must be plain text. Semantic MediaWiki 7 wraps
		// values such as dates in HTML (e.g. <time>...</time>) in
		// getLongHTMLText(), which the parser then strips when expanding the
		// template, losing the value. Strip the markup so the text survives.
		return strip_tags(
			DataValueFactory::getInstance()->newDataValueByItem( $dataItem )->getLongHTMLText()
		);
	}

	private function parameter( string $name, string $value ): string {
		return $name . '=' . $value;
	}
}
