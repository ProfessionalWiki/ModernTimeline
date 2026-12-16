<?php

declare( strict_types = 1 );

namespace ModernTimeline;

use ModernTimeline\ResultFacade\ResultFormat;
use ModernTimeline\ResultFacade\ResultSimplifier;
use ModernTimeline\ResultFacade\ResultFormatRegistry;
use ModernTimeline\ResultFacade\SimpleQueryResult;
use ModernTimeline\ResultFacade\SubjectCollection;
use MediaWiki\Parser\Parser;
use ParamProcessor\Param;
use ParamProcessor\ProcessedParam;
use ParamProcessor\ProcessingResult;
use SMW\Parser\RecursiveTextProcessor;
use SMW\Query\QueryContext;
use SMW\Query\QueryResult;
use SMW\Query\ResultPrinter;
use SMW\Query\Query;

class ModernTimelinePrinter implements ResultPrinter {

	private ResultFormat $format;
	private bool $queryIsInline = false;
	private ?Parser $queryParser = null;

	public function __construct() {
		$registry = new ResultFormatRegistry();

		$registry->newFormat()
			->withName( 'moderntimeline' )
			->andMessageKey( 'modern-timeline-format-name' )
			->andParameterDefinitions( TimelineOptions::getTimelineParameterDefinitions() )
			->andPresenterBuilder( function() {
				return new TimelinePresenter( $this->getPageParser() );
			} )
			->register();

		$this->format = $registry->getFormatByName( 'moderntimeline' );
	}

	private function getPageParser(): ?Parser {
		// On special pages, such as Special:Ask, the query can come from the request.
		if ( $this->queryIsInline && $this->queryParser !== null && $this->isRenderingPage( $this->queryParser ) ) {
			return $this->queryParser;
		}

		return null;
	}

	private function isRenderingPage( Parser $parser ): bool {
		// A parser that never parsed has no options. Parsoid and Parser::preprocess() run it in another output type,
		// which leaves extension tags unparsed, and once a parse is over, its output holds the text.
		return $parser->getOptions() !== null
			&& $parser->getOutputType() === Parser::OT_HTML
			&& !$parser->getOutput()->hasText();
	}

	public function getName(): string {
		return wfMessage( $this->format->getNameMessageKey() )->text();
	}

	public function getParamDefinitions( array $definitions ) {
		return array_merge( $definitions, $this->format->getParameterDefinitions() );
	}

	/**
	 * @param QueryResult $result
	 * @param Param[] $parameters
	 * @param int $outputMode
	 *
	 * @return string
	 */
	public function getResult( QueryResult $result, array $parameters, $outputMode ): string {
		return $this->format->buildPresenter()->presentResult(
			new SimpleQueryResult(
				$this->simplifyResult( $result ),
				$this->newProcessingResultFromParams( $parameters )
			)
		);
	}

	private function simplifyResult( QueryResult $result ): SubjectCollection {
		return ( new ResultSimplifier() )->newSubjectCollection( $result );
	}

	/**
	 * This is code copied over from ParamProcessor to go from the deprecated Param[] to ProcessingResult.
	 * Once the main ResultPrinter interface has been migrated away from Param this can be removed.
	 */
	private function newProcessingResultFromParams( array $params ): ProcessingResult {
		$parameters = [];

		foreach ( $params as $param ) {
			$processedParam = new ProcessedParam(
				$param->getName(),
				$param->getValue(),
				$param->wasSetToDefault()
			);

			if ( !$param->wasSetToDefault() ) {
				$processedParam->setOriginalName( $param->getOriginalName() );
				$processedParam->setOriginalValue( $param->getOriginalValue() );
			}

			$parameters[$processedParam->getName()] = $processedParam;
		}

		return new ProcessingResult(
			$parameters,
			[]
		);
	}

	public function getQueryMode( $context ): int {
		return Query::MODE_INSTANCES;
	}

	public function setShowErrors( $show ): void {
	}

	public function setContext( int $context ): void {
		$this->queryIsInline = $context !== QueryContext::SPECIAL_PAGE;
	}

	public function isExportFormat(): bool {
		return false;
	}

	public function getDefaultSort(): string {
		return 'ASC';
	}

	public function isDeferrable(): bool {
		return false;
	}

	public function supportsRecursiveAnnotation(): bool {
		return false;
	}

	public function setRecursiveTextProcessor( RecursiveTextProcessor $recursiveTextProcessor ): void {
		$this->queryParser = $recursiveTextProcessor->getParser();
	}
}
