/**
 * Groups map points by what is drawn, not by a distance: a point is a 30px
 * badge, a group is a pill (14px padding, the count, up to three carrier
 * slots) 32px high, and two markers are merged as soon as their boxes touch.
 * A merged group is drawn at the mean position of its members with its own,
 * wider box, so the pass repeats until no two boxes touch. Pure: the caller
 * supplies the projection (pixels at the zoom being drawn).
 */
export const BADGE_SIZE = 30;
export const PILL_HEIGHT = 32;
const GAP = 2;
const CELL = 128;

export const carrierSlots = ( carriers ) =>
	carriers > 3 ? 3 : carriers;

export const pillWidth = ( count, carriers ) => {
	const slots = carrierSlots( carriers );
	return (
		14 +
		Math.max( 16, String( count ).length * 8 ) +
		( slots ? 4 + slots * 16 + ( slots - 1 ) * 2 : 0 )
	);
};

const sizeOf = ( group, hasLogo ) => {
	if ( group.members.length === 1 ) {
		return [ BADGE_SIZE, BADGE_SIZE ];
	}
	const carriers = new Set(
		group.members.map( ( member ) => member.carrier ).filter( hasLogo )
	);
	return [ pillWidth( group.members.length, carriers.size ), PILL_HEIGHT ];
};

const touch = ( a, b ) =>
	Math.abs( a.x - b.x ) < ( a.w + b.w ) / 2 + GAP &&
	Math.abs( a.y - b.y ) < ( a.h + b.h ) / 2 + GAP;

/**
 * @param {Array}    points  `{ id, lat, lng, carrier }`
 * @param {Function} project point => `{ x, y }` in pixels at the drawn zoom
 * @param {Function} hasLogo carrier => whether it has a logo on the pill
 * @return {Array} `{ members, x, y, w, h }`, x/y the box centre in pixels
 */
export const groupMarkers = ( points, project, hasLogo ) => {
	let groups = points.map( ( point ) => {
		const { x, y } = project( point );
		return { members: [ point ], x, y, sx: x, sy: y, w: BADGE_SIZE, h: BADGE_SIZE };
	} );

	let merged = true;
	while ( merged ) {
		merged = false;
		const grid = new Map();
		groups.forEach( ( group, index ) => {
			const key = `${ Math.floor( group.x / CELL ) },${ Math.floor( group.y / CELL ) }`;
			grid.set( key, [ ...( grid.get( key ) || [] ), index ] );
		} );
		const dead = new Set();
		groups.forEach( ( group, index ) => {
			if ( dead.has( index ) ) {
				return;
			}
			const cx = Math.floor( group.x / CELL );
			const cy = Math.floor( group.y / CELL );
			for ( let dx = -1; dx <= 1; dx++ ) {
				for ( let dy = -1; dy <= 1; dy++ ) {
					for ( const other of grid.get( `${ cx + dx },${ cy + dy }` ) || [] ) {
						if ( other <= index || dead.has( other ) || ! touch( group, groups[ other ] ) ) {
							continue;
						}
						const o = groups[ other ];
						group.members = [ ...group.members, ...o.members ];
						group.sx += o.sx;
						group.sy += o.sy;
						group.x = group.sx / group.members.length;
						group.y = group.sy / group.members.length;
						[ group.w, group.h ] = sizeOf( group, hasLogo );
						dead.add( other );
						merged = true;
					}
				}
			}
		} );
		groups = groups.filter( ( group, index ) => ! dead.has( index ) );
	}

	return groups;
};
