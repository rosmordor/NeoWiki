<template>
	<div class="ext-neowiki-text-display">
		<span v-for="( line, index ) in lines" :key="index">
			<br v-if="index > 0">{{ line }}
		</span>
	</div>
</template>

<script setup lang="ts">
import { ValueType } from '@/domain/Value.ts';
import { computed } from 'vue';
import { ValueDisplayProps } from '@/components/Value/ValueDisplayContract.ts';
import { TextProperty } from '@/domain/propertyTypes/Text.ts';

const props = defineProps<ValueDisplayProps<TextProperty>>();

const values = computed( () => {
	if ( props.value.type !== ValueType.String ) {
		return [ '' ];
	}
	return props.value.parts.filter( ( part ) => part.trim() !== '' );
} );

const lines = computed( () => values.value.join( ', ' ).split( '\n' ) );
</script>

<style lang="less">
.ext-neowiki-text-display {
	white-space: pre-wrap;
}
</style>
