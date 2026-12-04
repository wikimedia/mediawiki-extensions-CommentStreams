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

module.exports = ( function () {
	'use strict';

	function Querier() {
	}

	Querier.prototype.queryComment = function ( entityId, reply ) {
		const self = this;
		new mw.Api()
			.get( {
				action: 'csquerycomment',
				entityid: entityId
			} )
			.done( ( data ) => {
				if ( data.csquerycomment === undefined ) {
					self.reportError( 'invalid', reply );
				}
				reply( data.csquerycomment );
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.queryReply = function ( entityId, reply ) {
		const self = this;
		new mw.Api()
			.get( {
				action: 'csqueryreply',
				entityid: entityId
			} )
			.done( ( data ) => {
				if ( data.csqueryreply === undefined ) {
					self.reportError( 'invalid', reply );
				}
				reply( data.csqueryreply );
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.deleteComment = function ( entityId, reply ) {
		const self = this;
		new mw.Api()
			.post( {
				action: 'csdeletecomment',
				entityid: entityId,
				token: mw.user.tokens.get( 'csrfToken' )
			} )
			.done( () => {
				reply();
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.deleteReply = function ( entityId, reply ) {
		const self = this;
		new mw.Api()
			.post( {
				action: 'csdeletereply',
				entityid: entityId,
				token: mw.user.tokens.get( 'csrfToken' )
			} )
			.done( () => {
				reply();
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	/**
	 * After a post that created a temporary account, reload the page so that it
	 * picks up the new user and CSRF token, or follow the login redirect if a
	 * TempUserCreatedRedirect hook set one.
	 *
	 * @param {Object} postData API response
	 * @param {number} entityId ID of the new comment or reply
	 * @return {boolean} whether the page is being reloaded
	 */
	Querier.prototype.handleTempUserCreated = function ( postData, entityId ) {
		// The legacy API format sends true as an empty string
		if ( postData.tempusercreated === undefined ) {
			return false;
		}
		if ( postData.tempusercreatedredirect ) {
			window.location.href = postData.tempusercreatedredirect;
		} else {
			window.location.hash = 'cs-comment-' + entityId;
			window.location.reload();
		}
		return true;
	};

	Querier.prototype.postComment = function (
		commenttitle,
		wikitext,
		associatedid,
		commentblockname,
		reply
	) {
		const self = this;
		const data = {
			action: 'cspostcomment',
			wikitext: wikitext,
			associatedid: associatedid,
			commenttitle: commenttitle,
			returnto: mw.config.get( 'wgPageName' ),
			token: mw.user.tokens.get( 'csrfToken' )
		};
		if ( commentblockname !== null ) {
			data.commentblockname = commentblockname;
		}
		new mw.Api()
			.post( data )
			.done( ( postData ) => {
				if ( postData.cspostcomment === undefined ) {
					self.reportError( 'invalid', reply );
				}
				if ( self.handleTempUserCreated( postData, postData.cspostcomment ) ) {
					return;
				}
				self.queryComment( postData.cspostcomment, reply );
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.postReply = function (
		wikitext,
		parentid,
		reply
	) {
		const self = this;
		const data = {
			action: 'cspostreply',
			parentid: parentid,
			wikitext: wikitext,
			returnto: mw.config.get( 'wgPageName' ),
			token: mw.user.tokens.get( 'csrfToken' )
		};
		new mw.Api()
			.post( data )
			.done( ( postData ) => {
				if ( postData.cspostreply === undefined ) {
					self.reportError( 'invalid', reply );
				}
				if ( self.handleTempUserCreated( postData, postData.cspostreply ) ) {
					return;
				}
				self.queryReply( postData.cspostreply, reply );
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.editComment = function ( commenttitle, wikitext, entityId, reply ) {
		const self = this;
		const params = {
			action: 'cseditcomment',
			entityid: entityId,
			wikitext: wikitext,
			commenttitle: commenttitle,
			token: mw.user.tokens.get( 'csrfToken' )
		};
		new mw.Api()
			.post( params )
			.done( () => {
				self.queryComment( entityId, reply );
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.editReply = function ( wikitext, entityId, reply ) {
		const self = this;
		const params = {
			action: 'cseditreply',
			entityid: entityId,
			wikitext: wikitext,
			token: mw.user.tokens.get( 'csrfToken' )
		};
		new mw.Api()
			.post( params )
			.done( () => {
				self.queryReply( entityId, reply );
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.vote = function ( entityId, vote, reply ) {
		const self = this;
		new mw.Api()
			.post( {
				action: 'csvote',
				entityid: entityId,
				vote: vote,
				token: mw.user.tokens.get( 'csrfToken' )
			} )
			.done( () => {
				reply();
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.watch = function ( entityId, action, reply ) {
		const self = this;
		new mw.Api()
			.post( {
				action: action ? 'cswatch' : 'csunwatch',
				entityid: entityId,
				token: mw.user.tokens.get( 'csrfToken' )
			} )
			.done( () => {
				reply();
			} )
			.fail( ( code, error ) => {
				self.reportError( error, reply );
			} );
	};

	Querier.prototype.reportError = function ( error, reply ) {
		if (
			error === 'invalid' ||
		error.error === undefined ||
		error.error.code === undefined ||
		error.error[ '*' ] === undefined
		) {
			reply( {
				error: 'commentstreams-api-error-invalid'
			} );
		} else if ( error.error.code === 'nosuchpageid' ) {
			reply( {
				error: 'commentstreams-api-error-commentnotfound'
			} );
		} else if ( error.error.code === 'badtoken' ) {
			reply( {
				error: 'commentstreams-api-error-notloggedin'
			} );
		} else {
		// These types of errors should never happen, but in the case of install errors,
		// syntax errors during development, or conflicting extensions, they could happen.
		// Since there is no other good way of debugging them, they will be displayed.
			reply( {
				error: error.error.info || error.error[ '*' ]
			} );
		}
	};

	return Querier;
}() );
