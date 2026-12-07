/* global afterEach, beforeEach, describe, expect, it */

import { MAX_ROTATIONS, rotationCap, rotationGate } from '../rotation.js';

describe( 'rotation cap', () => {
	it( 'honours the publisher number and will not exceed the hard stop', () => {
		expect( rotationCap( 6 ) ).toBe( 6 );
		expect( rotationCap( 0 ) ).toBe( 0 );
		expect( rotationCap( 400 ) ).toBe( MAX_ROTATIONS );
	} );

	it( 'falls back to the hard stop when the key is absent or unreadable', () => {
		expect( rotationCap( undefined ) ).toBe( MAX_ROTATIONS );
		expect( rotationCap( 'often' ) ).toBe( MAX_ROTATIONS );
	} );
} );

describe( 'rotation gate', () => {
	let root;
	let toggle;
	let link;
	let reduced;

	beforeEach( () => {
		reduced = false;
		window.matchMedia = ( query ) => ( {
			matches:
				query === '(prefers-reduced-motion: reduce)' ? reduced : false,
		} );
		document.body.innerHTML = `
			<a href="/elsewhere" id="outside">Article link</a>
			<div class="aggr-slot">
				<span class="aggr-slot__label">Advertisement</span>
				<div class="aggr-slot__canvas"><a href="/ads/c/token"><img alt="Spring sale"></a></div>
				<button type="button" class="aggr-slot__rotation" data-aggr-rotation-toggle aria-label="Pause ad rotation"
					data-pause-label="Pause ad rotation" data-resume-label="Resume ad rotation"></button>
			</div>`;
		root = document.querySelector( '.aggr-slot' );
		toggle = root.querySelector( '[data-aggr-rotation-toggle]' );
		link = root.querySelector( '.aggr-slot__canvas a' );
	} );

	afterEach( () => {
		delete window.matchMedia;
		document.body.replaceChildren();
	} );

	it( 'reveals the pause control and lets rotation proceed when nobody is using the slot', () => {
		const gate = rotationGate( root );

		expect( toggle.classList.contains( 'is-active' ) ).toBe( true );
		expect( gate.allows() ).toBe( true );
	} );

	it( 'pauses and resumes from the control, saying which it will do next', () => {
		const gate = rotationGate( root );

		toggle.click();
		document.getElementById( 'outside' ).focus();
		expect( gate.allows() ).toBe( false );
		expect( toggle.getAttribute( 'aria-label' ) ).toBe(
			'Resume ad rotation'
		);
		expect( toggle.classList.contains( 'is-paused' ) ).toBe( true );

		toggle.click();
		expect( toggle.getAttribute( 'aria-label' ) ).toBe(
			'Pause ad rotation'
		);
		expect( toggle.classList.contains( 'is-paused' ) ).toBe( false );
		expect( gate.allows() ).toBe( true );
	} );

	it( 'waits while focus is on the ad, but not because the control itself is focused', () => {
		const gate = rotationGate( root );

		link.focus();
		expect( gate.allows() ).toBe( false );

		toggle.focus();
		expect( gate.allows() ).toBe( true );
	} );

	it( 'waits while a pointer is over the slot', () => {
		const gate = rotationGate( root );

		root.dispatchEvent( new window.Event( 'pointerenter' ) );
		expect( gate.allows() ).toBe( false );

		root.dispatchEvent( new window.Event( 'pointerleave' ) );
		expect( gate.allows() ).toBe( true );
	} );

	it( 'waits while a video the visitor started has not finished', () => {
		const gate = rotationGate( root );
		const video = document.createElement( 'video' );
		root.querySelector( '.aggr-slot__canvas' ).replaceChildren( video );

		expect( gate.allows() ).toBe( false );

		Object.defineProperty( video, 'ended', { value: true } );
		expect( gate.allows() ).toBe( true );
	} );

	it( 'stops when the visitor asks for reduced motion', () => {
		const gate = rotationGate( root );

		reduced = true;
		expect( gate.allows() ).toBe( false );
	} );

	it( 'hides the control when rotation ends, but not out from under focus', () => {
		const gate = rotationGate( root );

		toggle.focus();
		gate.stop();
		expect( toggle.classList.contains( 'is-active' ) ).toBe( true );

		document.getElementById( 'outside' ).focus();
		expect( toggle.classList.contains( 'is-active' ) ).toBe( false );
	} );
} );
