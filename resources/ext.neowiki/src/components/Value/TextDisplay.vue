<template>
	<div class="ext-neowiki-text-display">
		<span v-for="( line, index ) in lines" :key="index">
			<br v-if="index > 0">{{ line }}
		</span>
	</div>
</template>

<script setup lang="ts">
import { ValueType } from '@/domain/Value.ts';
import { computed, inject } from 'vue';
import { SubjectSchemaNameKey, ValueDisplayProps } from '@/components/Value/ValueDisplayContract.ts';
import { TextProperty } from '@/domain/propertyTypes/Text.ts';

const props = defineProps<ValueDisplayProps<TextProperty>>();
const schemaName = inject( SubjectSchemaNameKey, null );

const values = computed( () => {
	if ( props.value.type !== ValueType.String ) {
		return [ '' ];
	}
	return props.value.parts.filter( ( part ) => part.trim() !== '' );
} );

const lines = computed( () => {
	const configured = schemaName === null ? null :
		mw.config.get( 'wgNeoWikiTextPartsOnSeparateLines' ) as Record<string, unknown> | null;
	const properties = schemaName === null ? undefined : configured?.[ schemaName.value ];
	const separator = Array.isArray( properties ) && properties.includes( props.property.name.toString() ) ? '\n' : ', ';
	return values.value.join( separator ).split( '\n' );
} );
</script>

<style lang="less">
.ext-neowiki-text-display {
	white-space: pre-wrap;
}
</style>
