<?php
/*
 * Permission is hereby granted, free of charge, to any person obtaining a
 * copy of this software and associated documentation files (the "Software"),
 * to deal in the Software without restriction, including without limitation
 * the rights to use, copy, modify, merge, publish, distribute, sublicense,
 * and/or sell copies of the Software, and to permit persons to whom the
 * Software is furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
 * FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
 * DEALINGS IN THE SOFTWARE.
 */

namespace MediaWiki\Extension\CommentStreams;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\CommentStreams\Log\CommentStreamsLogFactory;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\User\TempUser\TempUserCreator;
use Wikimedia\ParamValidator\ParamValidator;

class ApiCSPostReply extends ApiBase {
	use ApiCSTempUserTrait;

	/**
	 * @param ApiMain $main main module
	 * @param string $action name of this module
	 * @param ICommentStreamsStore $commentStreamsStore
	 * @param NotifierInterface $notifier
	 * @param CommentStreamsLogFactory $logFactory
	 * @param WikiPageFactory $wikiPageFactory
	 * @param TempUserCreator $tempUserCreator
	 * @param AuthManager $authManager
	 */
	public function __construct(
		ApiMain $main,
		string $action,
		private readonly ICommentStreamsStore $commentStreamsStore,
		private readonly NotifierInterface $notifier,
		private readonly CommentStreamsLogFactory $logFactory,
		private readonly WikiPageFactory $wikiPageFactory,
		private readonly TempUserCreator $tempUserCreator,
		private readonly AuthManager $authManager
	) {
		parent::__construct( $main, $action );
	}

	/**
	 * execute the API request
	 * @throws ApiUsageException
	 */
	public function execute() {
		if ( !$this->getPermissionManager()->userHasRight( $this->getUser(), 'cs-comment' ) ) {
			$this->dieWithError( 'commentstreams-api-error-post-permissions' );
		}

		$parentId = $this->getMain()->getVal( 'parentid' );
		$wikitext = $this->getMain()->getVal( 'wikitext' );

		$parentId = (int)$parentId;
		$parentComment = $this->commentStreamsStore->getComment( $parentId );
		if ( !$parentComment ) {
			$this->dieWithError( 'commentstreams-api-error-post-parentpagedoesnotexist' );
		} else {
			$associatedPage = $parentComment->getAssociatedPage();
			if ( !$associatedPage ) {
				$this->dieWithError( 'commentstreams-api-error-post-parentpagedoesnotexist' );
			} else {
				$user = $this->getPostingUser( $this->tempUserCreator, $this->authManager );
				$reply = $this->commentStreamsStore->insertReply(
					$user,
					$wikitext,
					$parentComment
				);

				if ( !$reply ) {
					$this->dieWithError( 'commentstreams-api-error-post' );
				} else {
					if ( $reply->getAssociatedPage() ) {
						$this->logFactory->logReplyAction( 'reply-create-v2', $user, $reply );
					}

					$this->getResult()->addValue( null, $this->getModuleName(), $reply->getId() );
					$this->addTempUserResult();

					$this->notifier->sendReplyNotifications(
						$reply,
						$this->wikiPageFactory->newFromTitle( $associatedPage ),
						$user,
						$parentComment

					);
				}
			}
		}
	}

	/**
	 * @return array allowed parameters
	 */
	public function getAllowedParams(): array {
		return [
			'wikitext' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true
			],
			'parentid' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true
			]
		] + $this->getCreateTempUserParams();
	}

	/**
	 * @return string indicates that this API module requires a CSRF token
	 */
	public function needstoken(): string {
		return 'csrf';
	}

}
