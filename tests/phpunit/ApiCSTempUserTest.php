<?php

namespace MediaWiki\Extension\CommentStreams\Tests;

use MediaWiki\Extension\CommentStreams\ICommentStreamsStore;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\User;

/**
 * @covers \MediaWiki\Extension\CommentStreams\ApiCSPostComment
 * @covers \MediaWiki\Extension\CommentStreams\ApiCSPostReply
 * @covers \MediaWiki\Extension\CommentStreams\ApiCSTempUserTrait
 * @covers \MediaWiki\Extension\CommentStreams\ApiCSVote
 * @covers \MediaWiki\Extension\CommentStreams\ApiCSWatch
 * @covers \MediaWiki\Extension\CommentStreams\WatchHelper
 * @group Database
 */
class ApiCSTempUserTest extends ApiTestCase {
	use TempUserTestTrait;

	private int $pageId;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( 'CommentStreamsEnableVoting', true );
		// CommentStreams grants cs-comment wherever the wiki grants edit, so a wiki where
		// anonymous users can't edit denies it to anonymous and temporary users
		$this->setGroupPermissions( '*', 'cs-comment', true );
		$this->pageId = $this->insertPage( 'DummyPage', 'Dummy content' )['id'];
	}

	public static function provideStoreModels(): array {
		return [
			'namespace page store' => [ 'namespace-page' ],
			'talk page store' => [ 'talk-page' ],
		];
	}

	private function getStore(): ICommentStreamsStore {
		return $this->getServiceContainer()->getService( 'CommentStreamsStore' );
	}

	private function getAnon(): User {
		return $this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' );
	}

	private function postComment( User $performer ): array {
		return $this->doApiRequestWithToken( [
			'action' => 'cspostcomment',
			'associatedid' => $this->pageId,
			'commenttitle' => 'Title',
			'wikitext' => 'Comment text',
		], null, $performer )[0];
	}

	/**
	 * @dataProvider provideStoreModels
	 */
	public function testAnonPostCreatesTempAccount( string $storeModel ) {
		$this->overrideConfigValue( 'CommentStreamsStoreModel', $storeModel );
		$this->enableAutoCreateTempUser();

		$result = $this->postComment( $this->getAnon() );
		$this->assertTrue( $result['tempusercreated'] );

		$store = $this->getStore();
		$comment = $store->getComment( $result['cspostcomment'] );
		$author = $this->getServiceContainer()->getUserFactory()->newFromUserIdentity( $comment->getAuthor() );
		$this->assertTrue( $author->isTemp() );
		$this->assertFalse( $store->isWatching( $comment, $author, DB_PRIMARY ) );

		$result = $this->doApiRequestWithToken( [
			'action' => 'cspostreply',
			'parentid' => $comment->getId(),
			'wikitext' => 'Reply text',
		], null, $this->getAnon() )[0];
		$this->assertTrue( $result['tempusercreated'] );
		$reply = $store->getReply( $result['cspostreply'] );
		$this->assertTrue(
			$this->getServiceContainer()->getUserNameUtils()->isTemp( $reply->getAuthor()->getName() )
		);
	}

	public function testAnonCannotPostWithoutAccountCreation() {
		$this->enableAutoCreateTempUser();
		$this->setGroupPermissions( '*', 'createaccount', false );
		$this->setGroupPermissions( '*', 'autocreateaccount', false );

		$this->expectApiErrorCode( 'commentstreams-api-error-post-permissions' );
		$this->postComment( $this->getAnon() );
	}

	public function testAnonPostWithoutTempAccounts() {
		$this->disableAutoCreateTempUser();

		$result = $this->postComment( $this->getAnon() );
		$this->assertArrayNotHasKey( 'tempusercreated', $result );
		$comment = $this->getStore()->getComment( $result['cspostcomment'] );
		$this->assertSame( '127.0.0.1', $comment->getAuthor()->getName() );
	}

	public function testNamedUserPostDoesNotCreateTempAccount() {
		$this->enableAutoCreateTempUser();
		$user = $this->getTestUser()->getUser();

		$result = $this->postComment( $user );
		$this->assertArrayNotHasKey( 'tempusercreated', $result );
		$comment = $this->getStore()->getComment( $result['cspostcomment'] );
		$this->assertSame( $user->getName(), $comment->getAuthor()->getName() );
		$this->assertTrue( $this->getStore()->isWatching( $comment, $user, DB_PRIMARY ) );
	}

	private function getTempUser(): User {
		return $this->getServiceContainer()->getTempUserCreator()
			->create( null, new FauxRequest() )->getUser();
	}

	public function testTempUserCannotVote() {
		$this->enableAutoCreateTempUser();
		$commentId = $this->postComment( $this->getTestSysop()->getUser() )['cspostcomment'];

		$this->expectApiErrorCode( 'commentstreams-api-error-vote-notloggedin' );
		$this->doApiRequestWithToken( [
			'action' => 'csvote',
			'entityid' => $commentId,
			'vote' => 1,
		], null, $this->getTempUser() );
	}

	public function testTempUserCannotWatch() {
		$this->enableAutoCreateTempUser();
		$commentId = $this->postComment( $this->getTestSysop()->getUser() )['cspostcomment'];

		$this->expectApiErrorCode( 'commentstreams-api-error-watch-notloggedin' );
		$this->doApiRequestWithToken( [
			'action' => 'cswatch',
			'entityid' => $commentId,
		], null, $this->getTempUser() );
	}
}
