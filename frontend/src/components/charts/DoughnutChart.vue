<script setup lang="ts">
import { computed } from 'vue';
import { Doughnut } from 'vue-chartjs';
import { Chart as ChartJS, ArcElement, Tooltip, Legend, type ChartOptions } from 'chart.js';
import { useThemeStore } from '@/stores/theme';

ChartJS.register(ArcElement, Tooltip, Legend);

const props = defineProps<{
  labels: string[];
  values: number[];
  colors: string[];
}>();

const themeStore = useThemeStore();

const chartData = computed(() => ({
  labels: props.labels,
  datasets: [
    {
      data: props.values,
      backgroundColor: props.colors,
      borderWidth: 0,
      hoverOffset: 4,
    },
  ],
}));

const options = computed<ChartOptions<'doughnut'>>(() => ({
  responsive: true,
  maintainAspectRatio: false,
  cutout: '68%',
  plugins: {
    legend: {
      position: 'bottom',
      labels: {
        color: themeStore.isDark ? '#F5F5F5' : '#171717',
        boxWidth: 10,
        padding: 16,
        usePointStyle: true,
      },
    },
  },
}));
</script>

<template>
  <div class="h-64 w-full">
    <Doughnut :data="chartData" :options="options" />
  </div>
</template>
