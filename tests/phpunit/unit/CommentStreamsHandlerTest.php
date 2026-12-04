<?php

namespace MediaWiki\Extension\CommentStreams\Tests\Unit;

use MediaWiki\Config\HashConfig;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\CommentStreams\CommentSerializer;
use MediaWiki\Extension\CommentStreams\CommentStreamsHandler;
use MediaWiki\Extension\CommentStreams\ICommentStreamsStore;
use MediaWiki\Extension\CommentStreams\NotifierInterface;
use MediaWiki\Output\OutputPage;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\User;
use MediaWikiUnitTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\CommentStreams\CommentStreamsHandler
 */
class CommentStreamsHandlerTest extends MediaWikiUnitTestCase {

	public function testGetTitleToShowCommentsFor_NamespacesDisabled() {
		$handler = TestingAccessWrapper::newFromObject( new CommentStreamsHandler(
			new ServiceOptions(
				CommentStreamsHandler::CONSTRUCTOR_OPTIONS,
				[ 'CommentStreamsExportCommentsAutomatically' => true ]
			),
			$this->createNoOpMock( ICommentStreamsStore::class ),
			$this->createNoOpMock( NotifierInterface::class ),
			$this->createNoOpMock( PermissionManager::class ),
			$this->createNoOpMock( CommentSerializer::class ),
			$this->createNoOpMock( NamespaceInfo::class ),
			$this->createNoOpMock( TempUserConfig::class ),
		) );
		/** @var CommentStreamsHandler $handler */

		$outputPage = $this->createMock( OutputPage::class );
		$context = $this->createMock( IContextSource::class );
		$context->method( 'getActionName' )->willReturn( 'view' );
		$outputPage->method( 'getContext' )->willReturn( $context );
		$outputPage->method( 'getConfig' )->willReturn( new HashConfig( [
			// Not using the NAMESPACES_DISABLED constant here to make sure that the value -1
			// will always work
			'CommentStreamsAllowedNamespaces' => -1,
		] ) );

		$parserOutput = $this->createMock( ParserOutput::class );
		$parserOutput->expects( $this->once() )
			->method( 'getExtensionData' )
			->with( CommentStreamsHandler::COMMENTS_DATA_KEY )
			->willReturn( null );

		$this->assertNull( $handler->getTitleToShowCommentsFor( $outputPage, $parserOutput ) );
	}

	public static function provideCanComment(): array {
		return [
			'no cs-comment right' => [ false, true, false, false, false ],
			'registered' => [ true, true, true, false, true ],
			'anon, temp accounts disabled' => [ true, false, false, false, true ],
			'anon, temp account will be created' => [ true, false, true, true, true ],
			'anon, temp accounts enabled but cannot be created' => [ true, false, true, false, false ],
		];
	}

	/**
	 * @dataProvider provideCanComment
	 */
	public function testCanComment(
		bool $hasRight, bool $registered, bool $tempEnabled, bool $shouldAutoCreate, bool $expected
	) {
		$permissionManager = $this->createMock( PermissionManager::class );
		$permissionManager->method( 'userHasRight' )->willReturn( $hasRight );
		$tempUserConfig = $this->createMock( TempUserConfig::class );
		$tempUserConfig->method( 'isEnabled' )->willReturn( $tempEnabled );
		$tempUserConfig->method( 'shouldAutoCreate' )->willReturn( $shouldAutoCreate );
		$user = $this->createMock( User::class );
		$user->method( 'isRegistered' )->willReturn( $registered );

		$handler = TestingAccessWrapper::newFromObject( new CommentStreamsHandler(
			new ServiceOptions(
				CommentStreamsHandler::CONSTRUCTOR_OPTIONS,
				[ 'CommentStreamsExportCommentsAutomatically' => true ]
			),
			$this->createNoOpMock( ICommentStreamsStore::class ),
			$this->createNoOpMock( NotifierInterface::class ),
			$permissionManager,
			$this->createNoOpMock( CommentSerializer::class ),
			$this->createNoOpMock( NamespaceInfo::class ),
			$tempUserConfig,
		) );

		$this->assertSame( $expected, $handler->canComment( $user ) );
	}
}
