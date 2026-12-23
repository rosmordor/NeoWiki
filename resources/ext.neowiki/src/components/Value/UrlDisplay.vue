<template>
	<div>
		<div v-for="( url, key ) in urls" :key="key">
			<a
				v-if="isHttpUrl( url )"
				:href="url"
				:title="url"
			>
				{{ fullUrls ? url : formatUrlForDisplay( url ) }}
			</a>
			<span v-else>
				{{ url }}
			</span>
		</div>
	</div>
</template>

<script setup lang="ts">
import { ValueType } from '@/domain/Value.ts';
import { computed, inject } from 'vue';
import { UrlProperty, formatUrlForDisplay, isHttpUrl } from '@/domain/propertyTypes/Url.ts';
import { FullUrlDisplayKey, ValueDisplayProps } from '@/components/Value/ValueDisplayContract.ts';

const props = defineProps<ValueDisplayProps<UrlProperty>>();

const fullUrls = inject( FullUrlDisplayKey, null );

const urls = computed( () => {
	if ( props.value.type !== ValueType.String ) {
		return '';
	}
	return props.value.parts.filter( ( url ) => url.trim() !== '' );
} );
</script>
