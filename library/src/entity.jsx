// Edit components for core's Entity Fields API (WordPress 7.2+): core imports this module and takes each field's Edit from its default export.
/** @jsxRuntime classic */
/** @jsx el */

const root = ( window.unleashwp = window.unleashwp || {} );

// Core reads "meta.key" as a path, but a post without meta must not throw.
function getValue( id ) {
	const key = id.slice( 'meta.'.length );
	return ( args ) => {
		const meta = args.item && args.item.meta;
		return meta && Object.prototype.hasOwnProperty.call( meta, key )
			? meta[ key ]
			: undefined;
	};
}

function setValue( id ) {
	const key = id.slice( 'meta.'.length );
	return ( args ) => {
		const meta = {};
		meta[ key ] = root.fields.toSend( args.value );
		return { meta };
	};
}

// Core takes one Edit per key for every post type; where the key is a field of core's own type, it is drawn plain.
function Plain( props ) {
	const el = window.wp.element.createElement;
	const name = props.field.id.slice( 'meta.'.length );
	const groups = Object.values( layoutOf( props.data ).groups || {} );
	const own = groups
		.map( ( group ) => ( group.plain || {} )[ name ] )
		.find( Boolean );
	return own ? (
		<root.fields.GroupFields
			group={ {
				sections: [ { type: '', items: [ { field: name } ] } ],
				plain: { [ name ]: own },
			} }
			meta={ props.data.meta }
			onChange={ ( edit ) => props.onChange( { meta: edit } ) }
		/>
	) : null;
}

function Edit( props ) {
	const el = window.wp.element.createElement;
	const fields = root.fields;
	const spec = ( ( root.entityFields || {} )[
		props.data && props.data.type
	] || {} )[ props.field.id ];
	if ( ! fields || ! fields.Control ) {
		return null;
	}
	if ( ! spec ) {
		return <Plain { ...props } />;
	}
	const C = window.wp.components;
	const Checked = fields.Checked;
	return (
		<div>
			{ fields.namesItself &&
			fields.namesItself( spec.type, spec.options ) ? null : (
				<C.BaseControl.VisualLabel>
					{ fields.marked( spec.label, spec.options ) }
				</C.BaseControl.VisualLabel>
			) }
			<Checked
				id={ props.field.id }
				options={ spec.options }
				value={ props.field.getValue( { item: props.data } ) }
			>
				<fields.Control
					inGroup={ true }
					id={ props.field.id }
					type={ spec.type }
					label={ spec.label }
					help={ spec.help }
					options={ spec.options }
					attributeType={ spec.attribute_type }
					value={ props.field.getValue( { item: props.data } ) }
					onChange={ ( value ) => {
						props.onChange(
							props.field.setValue( {
								item: props.data,
								value,
							} )
						);
					} }
				/>
			</Checked>
		</div>
	);
}

function layoutOf( item ) {
	return ( root.entityLayout || {} )[ item && item.type ] || {};
}

function MessageEdit( props ) {
	const el = window.wp.element.createElement;
	const message = ( layoutOf( props.data ).messages || {} )[ props.field.id ];
	if ( ! message || ! root.fields || ! root.fields.Message ) {
		return null;
	}
	return <root.fields.Message { ...message } />;
}

function holds( conditions, item ) {
	return (
		! conditions ||
		! root.fields ||
		! root.fields.shown ||
		root.fields.shown( conditions, ( item && item.meta ) || {} )
	);
}

function isVisible( id ) {
	return ( item ) => {
		const own =
			( ( root.entityConditions || {} )[ item && item.type ] || {} )[
				id
			] || ( ( layoutOf( item ).messages || {} )[ id ] || {} ).conditions;
		return (
			holds( own, item ) &&
			holds( ( layoutOf( item ).sections || {} )[ id ], item )
		);
	};
}

function GroupEdit( props ) {
	const el = window.wp.element.createElement;
	const C = window.wp.components;
	const fields = root.fields;
	const item = props.data || {};
	const group = ( layoutOf( item ).groups || {} )[ props.field.id ];
	if ( ! group || ! fields || ! fields.GroupFields ) {
		return null;
	}
	const drawn = fields.GroupFields( {
		group,
		specs: ( root.entityFields || {} )[ item.type ],
		conditions: ( root.entityConditions || {} )[ item.type ],
		meta: item.meta,
		onChange: ( edit ) => props.onChange( { meta: edit } ),
	} );
	if ( ! drawn ) {
		return null;
	}
	return (
		<C.PanelBody
			className="unleashwp-post-group"
			title={ group.title || undefined }
			initialOpen={ true }
		>
			{ drawn }
		</C.PanelBody>
	);
}

const parts = {};
Object.keys( root.entityFields || {} ).forEach( ( postType ) => {
	Object.keys( root.entityFields[ postType ] ).forEach( ( id ) => {
		parts[ id ] = {
			Edit,
			getValue: getValue( id ),
			setValue: setValue( id ),
		};
	} );
} );
Object.keys( root.entityLayout || {} ).forEach( ( postType ) => {
	Object.keys( root.entityLayout[ postType ].messages || {} ).forEach(
		( id ) => {
			parts[ id ] = {
				Edit: MessageEdit,
				getValue: () => null,
				setValue: () => ( {} ),
			};
		}
	);
} );
Object.keys( root.entityLayout || {} ).forEach( ( postType ) => {
	Object.keys( root.entityLayout[ postType ].groups || {} ).forEach(
		( id ) => {
			// Core draws its own types itself, but would drop the key of a cleared number.
			Object.keys(
				root.entityLayout[ postType ].groups[ id ].plain || {}
			).forEach( ( name ) => {
				const key = 'meta.' + name;
				parts[ key ] = parts[ key ] || {
					getValue: getValue( key ),
					setValue: setValue( key ),
				};
			} );
			parts[ id ] = {
				Edit: GroupEdit,
				getValue: () => null,
				setValue: () => ( {} ),
			};
		}
	);
} );
Object.keys( root.entityConditions || {} ).forEach( ( postType ) => {
	Object.keys( root.entityConditions[ postType ] ).forEach( ( id ) => {
		parts[ id ] = Object.assign( parts[ id ] || {}, {
			isVisible: isVisible( id ),
		} );
	} );
} );
Object.keys( root.entityLayout || {} ).forEach( ( postType ) => {
	const layout = root.entityLayout[ postType ];
	Object.keys( layout.messages || {} )
		.concat( Object.keys( layout.sections || {} ) )
		.forEach( ( id ) => {
			parts[ id ] = Object.assign( parts[ id ] || {}, {
				isVisible: isVisible( id ),
			} );
		} );
} );

export default parts;
