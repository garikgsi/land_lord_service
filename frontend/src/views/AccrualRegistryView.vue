<script setup lang="ts">
import ContractAccruals from '../components/ContractAccruals.vue';
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Начисления
      </h1>
      <p>
        Начисленные суммы, оплаты и остатки к оплате по договорам.
      </p>
    </div>
  </div>
  <section class="card">
    <ContractAccruals mobile-list />
  </section>
</template>
